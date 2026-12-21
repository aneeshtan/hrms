<?php

namespace App\Hr\Exits;

use Carbon\CarbonInterface;

/**
 * The arithmetic of a final settlement, from a country's rule set (`ExitRules`) and nothing else: it reads no records.
 * Each line carries its days, its daily rate, its amount and the working in words. A daily rate is a month's pay
 * times twelve over the days in a year the rule names; amounts are rounded to two decimals, days to two.
 *
 * @phpstan-type Line array{key: string, label: string, days: float|null, rate: float|null, amount: float, working: string}
 */
final class SettlementCalculator
{
    /** With "resignation reduces gratuity" on: the share kept by someone who resigns, by full years of service. */
    public const RESIGNATION_SHARES = [[3, 1 / 3, 'one third'], [5, 2 / 3, 'two thirds']];

    /**
     * Service in years from the joining date to the last working day, both counted: whole years by the calendar, and
     * the days left over as a share of that part year's own length (365 or 366).
     */
    public function serviceYears(CarbonInterface $joined, CarbonInterface $left): float
    {
        $end = $left->toImmutable()->startOfDay()->addDay();
        $start = $joined->toImmutable()->startOfDay();

        if ($end->lessThanOrEqualTo($start)) {
            return 0.0;
        }

        $years = (int) $start->diffInYears($end);
        $anniversary = $start->addYears($years);
        $rest = (int) $anniversary->diffInDays($end);
        $length = (int) $anniversary->diffInDays($anniversary->addYear());

        return round($years + $rest / max(1, $length), 4);
    }

    public function dailyRate(float $monthly, int $divisor): float
    {
        return $monthly * 12 / max(1, $divisor);
    }

    /**
     * Unused annual leave paid out.
     *
     * @param  array<string, mixed>  $rule
     * @return Line
     */
    public function leave(array $rule, float $basic, float $gross, float $days): array
    {
        $onBasic = $rule['leave_basis'] === 'basic';
        $rate = $this->dailyRate($onBasic ? $basic : $gross, (int) $rule['leave_divisor']);
        $days = round(max(0, $days), 2);

        return $this->line('leave', 'Unused annual leave', $days, $rate, $days * $rate, $this->days($days).' unused × '.$this->money($rate)
            .' a day ('.($onBasic ? 'basic' : 'gross').' pay × 12 ÷ '.$rule['leave_divisor'].')');
    }

    /**
     * Gratuity or severance: so many days of pay for each year of service, by tier, pro-rated for part of a year.
     *
     * @param  array<string, mixed>  $rule
     * @return Line
     */
    public function gratuity(array $rule, float $basic, float $gross, float $serviceYears, bool $resigned): array
    {
        $label = 'End-of-service gratuity';
        $tiers = (array) $rule['gratuity_tiers'];

        if ($tiers === []) {
            return $this->line('gratuity', $label, null, null, 0, 'No gratuity rule is entered for this country.');
        }

        $minimum = (int) $rule['gratuity_min_months'];

        if ($serviceYears * 12 < $minimum) {
            return $this->line('gratuity', $label, 0, null, 0, 'Under '.$minimum.' months of service: none.');
        }

        $onBasic = $rule['gratuity_basis'] === 'basic';
        $monthly = $onBasic ? $basic : $gross;
        $rate = $this->dailyRate($monthly, (int) $rule['gratuity_divisor']);
        $days = 0.0;
        $from = 0.0;
        $parts = [];

        foreach ($tiers as $tier) {
            $to = $tier['up_to_years'] === null ? $serviceYears : min($serviceYears, (float) $tier['up_to_years']);
            $span = max(0, $to - $from);

            if ($span > 0) {
                $days += $span * (float) $tier['days_per_year'];
                $parts[] = $this->number($span).' '.($span === 1.0 ? 'year' : 'years').' × '.$this->number((float) $tier['days_per_year']).' days';
                $from = $to;
            }
        }

        $days = round($days, 2);
        $amount = $days * $rate;
        $working = implode(' + ', $parts).' = '.$this->days($days).' × '.$this->money($rate).' a day ('.($onBasic ? 'basic' : 'gross').' pay × 12 ÷ '.$rule['gratuity_divisor'].')';

        if ($resigned && $rule['resignation_reduces']) {
            foreach (self::RESIGNATION_SHARES as [$underYears, $share, $words]) {
                if ($serviceYears < $underYears) {
                    $amount *= $share;
                    $working .= '; '.$words.' kept on resignation under '.$underYears.' years';
                    break;
                }
            }
        }

        $cap = $rule['gratuity_cap_months'];

        if ($cap !== null && $amount > $monthly * (float) $cap) {
            $amount = $monthly * (float) $cap;
            $working .= '; capped at '.$this->number((float) $cap).' months of '.($onBasic ? 'basic' : 'gross').' pay';
        }

        return $this->line('gratuity', $label, $days, $rate, $amount, $working);
    }

    /**
     * Notice pay: days above zero are owed to the person, days below zero are notice they did not serve.
     *
     * @param  array<string, mixed>  $rule
     * @return Line|null Nothing when no days are noted.
     */
    public function notice(array $rule, float $gross, int $days): ?array
    {
        if ($days === 0) {
            return null;
        }

        $rate = $this->dailyRate($gross, (int) $rule['notice_divisor']);
        $owed = $days > 0;

        return $this->line('notice', $owed ? 'Notice pay' : 'Notice not served', (float) abs($days), $rate, $days * $rate,
            $this->days(abs($days)).($owed ? ' of notice paid' : ' of notice not served').' × '.$this->money($rate).' a day (gross pay × 12 ÷ '.$rule['notice_divisor'].')');
    }

    /**
     * @param  list<Line>  $lines
     * @return array{earnings: float, deductions: float, net: float}
     */
    public function totals(array $lines): array
    {
        $amounts = array_map(fn (array $line): float => round((float) $line['amount'], 2), $lines);
        $earnings = round(array_sum(array_filter($amounts, fn (float $amount): bool => $amount > 0)), 2);
        $deductions = round(-array_sum(array_filter($amounts, fn (float $amount): bool => $amount < 0)), 2);

        return ['earnings' => $earnings, 'deductions' => $deductions, 'net' => round($earnings - $deductions, 2)];
    }

    /** @return Line */
    public function line(string $key, string $label, ?float $days, ?float $rate, float $amount, string $working): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'days' => $days,
            'rate' => $rate === null ? null : round($rate, 4),
            'amount' => round($amount, 2),
            'working' => $working,
        ];
    }

    private function days(float $days): string
    {
        return $this->number($days).' '.($days === 1.0 ? 'day' : 'days');
    }

    private function money(float $amount): string
    {
        return number_format($amount, 2);
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
