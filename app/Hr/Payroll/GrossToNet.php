<?php

namespace App\Hr\Payroll;

use App\Models\HrPayComponent;

/**
 * Works out one person's pay for a run, from gross to net. Every figure is counted in whole cents, so nothing is lost
 * or gained to rounding, and each amount is rounded to the cent once.
 *
 * - Fixed monthly components (basic, housing and the other parts of pay, a fixed deduction or employer cost) are paid
 *   for the calendar days employed in the month: amount × days paid ÷ days in the month. A whole month is not divided.
 * - A percentage of basic is taken of the basic for the days paid; a percentage of gross of the fixed monthly
 *   earnings for the days paid (before unpaid leave, overtime and one-off lines). A person can be taken out of a
 *   percentage component on their pay structure.
 * - Unpaid leave is deducted at the fixed monthly earnings ÷ days in the month for each unpaid day.
 * - Overtime is hours × monthly basic ÷ 240 (30 days of 8 hours) × the overtime component's rate. When the company set
 *   rates by kind of day (App\Hr\Attendance\OvertimeRates), each band is paid at its own rate instead.
 * - Approved expenses, a bonus, a final settlement and one-off lines are added as they are; a negative one is a
 *   deduction.
 * - A shortfall carried from an earlier month is deducted next.
 * - Loan instalments come last and only out of what is left, so they never make pay negative: an instalment that does
 *   not fit is taken in part or not at all, and the loan simply runs a month longer.
 * - If deductions are still larger than earnings, net pay is nil and the difference is carried to the next run.
 * - For the Wage Protection System, the net pay is split into fixed income (up to the fixed earnings) and variable.
 */
final class GrossToNet
{
    /** The hours of a month the hourly overtime rate is worked out on: 30 days of 8 hours. */
    public const HOURS_A_MONTH = 240;

    public const DEFAULT_OVERTIME_RATE = 1.25;

    /**
     * @param  array{
     *     currency: string,
     *     days_in_month: int,
     *     days_paid: float,
     *     unpaid_days?: float,
     *     overtime_hours?: float|null,
     *     overtime_bands?: list<array{band: string, label: string, hours: float|int|string, rate: float|int|string}>,
     *     components: iterable<HrPayComponent>,
     *     amounts: array<string, float|int|string>,
     *     off?: list<string>,
     *     expenses?: float,
     *     bonus?: float,
     *     settlement?: float,
     *     one_offs?: list<array{label: string, amount: float|int|string, component?: string|null}>,
     *     shortfall_in?: float,
     *     loans?: list<array{id: int, label: string, due: float|int|string}>,
     * }  $input
     * @return array{
     *     currency: string,
     *     days_in_month: int,
     *     days_paid: float,
     *     unpaid_days: float,
     *     earnings: list<array{code: string, label: string, amount: string, wps: string}>,
     *     deductions: list<array{code: string, label: string, amount: string, loan_id?: int}>,
     *     employer: list<array{code: string, label: string, amount: string}>,
     *     gross: string,
     *     total_deductions: string,
     *     employer_cost: string,
     *     net: string,
     *     shortfall: string,
     *     shortfall_in: string,
     *     wps_fixed: string,
     *     wps_variable: string,
     *     loans: array<int, string>,
     *     flags: list<string>,
     * }
     */
    public static function calculate(array $input): array
    {
        $daysInMonth = max(1, (int) $input['days_in_month']);
        $daysPaid = max(0.0, (float) $input['days_paid']);
        $unpaidDays = max(0.0, (float) ($input['unpaid_days'] ?? 0));
        $off = $input['off'] ?? [];
        $amounts = $input['amounts'];

        $earnings = [];
        $deductions = [];
        $employer = [];
        $flags = [];
        $monthlyFixedEarnings = 0;
        $basicMonthly = 0;
        $basicPaid = 0;
        $fixedPaid = 0;
        $percentages = [];
        $overtime = null;
        $unpaid = null;

        foreach ($input['components'] as $component) {
            if (! $component->is_active || $component->recurrence !== HrPayComponent::RECURRING) {
                continue;
            }

            if ($component->system_key === HrPayComponent::SYSTEM_OVERTIME) {
                $overtime = $component;

                continue;
            }

            if ($component->system_key === HrPayComponent::SYSTEM_UNPAID) {
                $unpaid = $component;

                continue;
            }

            if ($component->system_key === HrPayComponent::SYSTEM_LOAN) {
                continue;
            }

            if (in_array($component->method, [HrPayComponent::PERCENT_OF_BASIC, HrPayComponent::PERCENT_OF_GROSS], true)) {
                if (! in_array($component->code, $off, true)) {
                    $percentages[] = $component;
                }

                continue;
            }

            if ($component->method !== HrPayComponent::FIXED) {
                continue;
            }

            $monthly = self::cents($amounts[$component->code] ?? 0);

            if ($monthly <= 0) {
                continue;
            }

            $paid = $daysPaid >= $daysInMonth ? $monthly : self::share($monthly, $daysPaid, $daysInMonth);

            if ($component->kind === HrPayComponent::EARNING) {
                $monthlyFixedEarnings += $monthly;
                $fixedPaid += $paid;

                if ($component->system_key === 'basic') {
                    $basicMonthly += $monthly;
                    $basicPaid += $paid;
                }
            }

            self::add($component->kind, $component->code, $component->name, $paid, $component->wps_part, $earnings, $deductions, $employer);
        }

        foreach ($percentages as $component) {
            $base = $component->method === HrPayComponent::PERCENT_OF_BASIC ? $basicPaid : $fixedPaid;
            $amount = self::share($base, (float) $component->rate, 100);
            self::add($component->kind, $component->code, $component->name, $amount, $component->wps_part, $earnings, $deductions, $employer);
        }

        $hours = (float) ($input['overtime_hours'] ?? 0);

        $bands = array_values(array_filter($input['overtime_bands'] ?? [], fn (array $band): bool => (float) $band['hours'] > 0));

        if ($hours > 0 && $overtime !== null && $bands !== []) {
            foreach ($bands as $band) {
                $bandHours = (float) $band['hours'];
                $amount = (int) round($basicMonthly * $bandHours * (float) $band['rate'] / self::HOURS_A_MONTH);
                self::add(HrPayComponent::EARNING, $overtime->code, $overtime->name.', '.lcfirst((string) $band['label']).' ('.self::number($bandHours).' hours × '.self::number((float) $band['rate']).')', $amount, $overtime->wps_part, $earnings, $deductions, $employer);
            }
        } elseif ($hours > 0 && $overtime !== null) {
            $rate = $overtime->rate === null ? self::DEFAULT_OVERTIME_RATE : (float) $overtime->rate;
            $amount = (int) round($basicMonthly * $hours * $rate / self::HOURS_A_MONTH);
            self::add(HrPayComponent::EARNING, $overtime->code, $overtime->name.' ('.self::number($hours).' hours)', $amount, $overtime->wps_part, $earnings, $deductions, $employer);
        }

        if ($unpaidDays > 0) {
            $amount = self::share($monthlyFixedEarnings, $unpaidDays, $daysInMonth);
            self::add(HrPayComponent::DEDUCTION, $unpaid?->code ?? 'UNPAID', ($unpaid?->name ?? 'Unpaid leave').' ('.self::number($unpaidDays).' days)', $amount, HrPayComponent::WPS_FIXED, $earnings, $deductions, $employer);
        }

        foreach ([['expenses', 'EXPENSES', 'Expense reimbursement', 'Cash advance recovered'], ['bonus', 'BONUS_RUN', 'Bonus', 'Bonus recovered'], ['settlement', 'SETTLEMENT', 'Final settlement', 'Final settlement recovered']] as [$field, $code, $paidLabel, $takenLabel]) {
            $amount = self::cents($input[$field] ?? 0);

            if ($amount > 0) {
                self::add(HrPayComponent::EARNING, $code, $paidLabel, $amount, HrPayComponent::WPS_VARIABLE, $earnings, $deductions, $employer);
            } elseif ($amount < 0) {
                self::add(HrPayComponent::DEDUCTION, $code, $takenLabel, -$amount, HrPayComponent::WPS_VARIABLE, $earnings, $deductions, $employer);
            }
        }

        foreach ($input['one_offs'] ?? [] as $item) {
            $amount = self::cents($item['amount']);
            $code = ($item['component'] ?? null) ?: 'ONE_OFF';
            $wps = (string) ($item['wps'] ?? HrPayComponent::WPS_VARIABLE);

            if ($amount > 0) {
                self::add(HrPayComponent::EARNING, $code, $item['label'], $amount, $wps, $earnings, $deductions, $employer);
            } elseif ($amount < 0) {
                self::add(HrPayComponent::DEDUCTION, $code, $item['label'], -$amount, $wps, $earnings, $deductions, $employer);
            }
        }

        $shortfallIn = self::cents($input['shortfall_in'] ?? 0);

        if ($shortfallIn > 0) {
            self::add(HrPayComponent::DEDUCTION, 'SHORTFALL', 'Shortfall carried from an earlier month', $shortfallIn, HrPayComponent::WPS_FIXED, $earnings, $deductions, $employer);
        }

        $gross = array_sum(array_column($earnings, 'cents'));
        $left = $gross - array_sum(array_column($deductions, 'cents'));
        $taken = [];

        foreach ($input['loans'] ?? [] as $loan) {
            $due = self::cents($loan['due']);
            $take = max(0, min($due, $left));

            if ($take < $due) {
                $flags[] = $take === 0
                    ? $loan['label'].': the instalment of '.self::money($due).' does not fit in this month\'s pay and is not taken; the loan runs a month longer.'
                    : $loan['label'].': only '.self::money($take).' of the instalment of '.self::money($due).' fits in this month\'s pay; the rest is taken later.';
            }

            if ($take > 0) {
                $deductions[] = ['code' => 'LOAN', 'label' => $loan['label'], 'cents' => $take, 'wps' => HrPayComponent::WPS_FIXED, 'loan_id' => (int) $loan['id']];
                $left -= $take;
            }

            $taken[(int) $loan['id']] = $take;
        }

        $shortfall = 0;

        if ($left < 0) {
            $shortfall = -$left;
            $left = 0;
            $flags[] = 'Deductions are larger than pay by '.self::money($shortfall).'. Net pay is nil and the shortfall is carried to the next run.';
        }

        $fixedEarned = array_sum(array_map(fn (array $line): int => $line['wps'] === HrPayComponent::WPS_FIXED ? $line['cents'] : 0, $earnings));
        $wpsFixed = min($left, $fixedEarned);

        return [
            'currency' => strtoupper($input['currency']),
            'days_in_month' => $daysInMonth,
            'days_paid' => $daysPaid,
            'unpaid_days' => $unpaidDays,
            'earnings' => self::lines($earnings, true),
            'deductions' => self::lines($deductions, false),
            'employer' => self::lines($employer, false),
            'gross' => self::money($gross),
            'total_deductions' => self::money(array_sum(array_column($deductions, 'cents'))),
            'employer_cost' => self::money(array_sum(array_column($employer, 'cents'))),
            'net' => self::money($left),
            'shortfall' => self::money($shortfall),
            'shortfall_in' => self::money($shortfallIn),
            'wps_fixed' => self::money($wpsFixed),
            'wps_variable' => self::money($left - $wpsFixed),
            'loans' => array_map(fn (int $cents): string => self::money($cents), $taken),
            'flags' => $flags,
        ];
    }

    /** An amount of money in whole cents, rounded half away from zero to the cent first. */
    public static function cents(float|int|string|null $amount): int
    {
        return (int) round(round((float) $amount, 2) * 100);
    }

    /** Cents as a plain decimal with two places, e.g. "1548.39". */
    public static function money(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $cents = abs($cents);

        return $sign.intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /** A share of an amount in cents, rounded to the cent: cents × part ÷ whole. */
    public static function share(int $cents, float $part, float $whole): int
    {
        return $whole <= 0 ? 0 : (int) round($cents * $part / $whole);
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /**
     * @param  list<array{code: string, label: string, cents: int, wps: string}>  $earnings
     * @param  list<array{code: string, label: string, cents: int, wps: string}>  $deductions
     * @param  list<array{code: string, label: string, cents: int, wps: string}>  $employer
     */
    private static function add(string $kind, string $code, string $label, int $cents, string $wps, array &$earnings, array &$deductions, array &$employer): void
    {
        if ($cents <= 0) {
            return;
        }

        $line = ['code' => $code, 'label' => $label, 'cents' => $cents, 'wps' => $wps];

        match ($kind) {
            HrPayComponent::EARNING => $earnings[] = $line,
            HrPayComponent::DEDUCTION => $deductions[] = $line,
            default => $employer[] = $line,
        };
    }

    /**
     * @param  list<array{code: string, label: string, cents: int, wps: string, loan_id?: int}>  $lines
     * @return list<array<string, mixed>>
     */
    private static function lines(array $lines, bool $withWps): array
    {
        return array_map(function (array $line) use ($withWps): array {
            $out = ['code' => $line['code'], 'label' => $line['label'], 'amount' => self::money($line['cents'])];

            if ($withWps) {
                $out['wps'] = $line['wps'];
            }

            if (isset($line['loan_id'])) {
                $out['loan_id'] = $line['loan_id'];
            }

            return $out;
        }, $lines);
    }
}
