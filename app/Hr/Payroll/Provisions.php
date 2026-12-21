<?php

namespace App\Hr\Payroll;

use App\Audit\AuditLogger;
use App\Auth\Role;
use App\Hr\Exits\ExitRules;
use App\Hr\Exits\SettlementCalculator;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Org\Pay;
use App\Models\HrCompany;
use App\Models\HrProvisionSnapshot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * What a company owes its people if they all left at a month end: end-of-service gratuity and unused annual leave,
 * worked out with the same rules and arithmetic as a final settlement (the company country's rule set; service from
 * the joining date; leave earned day by day this year, plus adjustments, less leave taken). HR takes a snapshot at
 * each month end so the next month shows the movement. These are estimates for the accounts, not amounts paid.
 *
 * @phpstan-type Row array{user: User, cost_centre_id: int|null, currency: string, service_years: float, leave_days: float, gratuity: float, gratuity_working: string, leave: float, leave_working: string, total: float, previous: float|null, movement: float|null}
 */
final class Provisions
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Pay $pay,
        private readonly LeaveDesk $leave,
        private readonly ExitRules $rules,
        private readonly SettlementCalculator $calculator,
        private readonly PayAccess $payAccess,
    ) {}

    /**
     * The provisions of a company at a month end, person by person, with totals by currency and the movement against
     * the latest snapshot taken before that month.
     *
     * @return array{rows: list<Row>, missing: list<string>, totals: array<string, array{gratuity: float, leave: float, total: float, previous: float|null, movement: float|null}>, country: string, previous: string|null, snapshot: bool}
     */
    public function forMonth(HrCompany $company, int $year, int $month): array
    {
        $end = CarbonImmutable::create($year, $month, 1)->endOfMonth()->startOfDay();
        [$country, $rule] = $this->rules->for($company->country);
        $previous = $this->previousSnapshot($company, $year, $month);
        $before = $previous === null ? collect() : $this->snapshotRows($company, $previous['year'], $previous['month']);
        $rows = [];
        $missing = [];

        foreach ($this->people($company, $end) as $person) {
            $joined = $person->employeeProfile?->joined_on;
            $pay = $this->pay->current($person, $end);

            if ($joined === null || $pay === null) {
                $missing[] = $person->name.': '.($joined === null ? 'no joining date' : 'no pay').' on file.';

                continue;
            }

            $basic = $pay->amount('basic');
            $gross = $pay->gross();
            $years = $this->calculator->serviceYears($joined, $end);
            $leaveDays = $this->unusedLeaveAt($person, $joined, $end);
            $gratuity = $this->calculator->gratuity($rule, $basic, $gross, $years, false);
            $leaveLine = $this->calculator->leave($rule, $basic, $gross, $leaveDays);
            $total = round($gratuity['amount'] + $leaveLine['amount'], 2);
            $was = $before->get($person->id);

            $rows[] = [
                'user' => $person,
                'cost_centre_id' => $person->employeeProfile?->cost_centre_id,
                'currency' => strtoupper((string) ($pay->currency ?: 'USD')),
                'service_years' => $years,
                'leave_days' => $leaveDays,
                'gratuity' => $gratuity['amount'],
                'gratuity_working' => $gratuity['working'],
                'leave' => $leaveLine['amount'],
                'leave_working' => $leaveLine['working'],
                'total' => $total,
                'previous' => $was?->total(),
                'movement' => $previous === null ? null : round($total - (float) $was?->total(), 2),
            ];
        }

        $totals = [];

        foreach ($rows as $row) {
            $sum = $totals[$row['currency']] ?? ['gratuity' => 0.0, 'leave' => 0.0, 'total' => 0.0, 'previous' => null, 'movement' => null];
            $sum['gratuity'] = round($sum['gratuity'] + $row['gratuity'], 2);
            $sum['leave'] = round($sum['leave'] + $row['leave'], 2);
            $sum['total'] = round($sum['total'] + $row['total'], 2);
            $totals[$row['currency']] = $sum;
        }

        if ($previous !== null) {
            foreach ($before->groupBy('currency') as $currency => $snapshots) {
                $totals[$currency] ??= ['gratuity' => 0.0, 'leave' => 0.0, 'total' => 0.0, 'previous' => null, 'movement' => null];
            }

            foreach ($totals as $currency => $sum) {
                $was = round((float) $before->where('currency', $currency)->sum(fn (HrProvisionSnapshot $snapshot): float => $snapshot->total()), 2);
                $totals[$currency]['previous'] = $was;
                $totals[$currency]['movement'] = round($sum['total'] - $was, 2);
            }
        }

        ksort($totals);

        return [
            'rows' => $rows,
            'missing' => $missing,
            'totals' => $totals,
            'country' => $country,
            'previous' => $previous === null ? null : CarbonImmutable::create($previous['year'], $previous['month'], 1)->format('F Y'),
            'snapshot' => HrProvisionSnapshot::query()->where('company_id', $company->id)->where('year', $year)->where('month', $month)->exists(),
        ];
    }

    /**
     * Keeps every person's provisions at the month end, replacing a snapshot already taken for that month.
     *
     * @return int The people kept.
     */
    public function takeSnapshot(HrCompany $company, int $year, int $month, User $actor): int
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizeCompany($actor, $company);

        $end = CarbonImmutable::create($year, $month, 1)->endOfMonth()->startOfDay();

        if ($end->gt(LeaveDesk::today())) {
            throw new LeaveDenied($end->format('F Y').' has not ended yet. Take its snapshot on or after '.$end->format('j M Y').'.');
        }

        $rows = $this->forMonth($company, $year, $month)['rows'];

        DB::transaction(function () use ($company, $year, $month, $rows, $actor): void {
            HrProvisionSnapshot::query()->where('company_id', $company->id)->where('year', $year)->where('month', $month)->delete();

            foreach ($rows as $row) {
                HrProvisionSnapshot::query()->create([
                    'company_id' => $company->id,
                    'year' => $year,
                    'month' => $month,
                    'user_id' => $row['user']->id,
                    'cost_centre_id' => $row['cost_centre_id'],
                    'currency' => $row['currency'],
                    'service_years' => $row['service_years'],
                    'leave_days' => $row['leave_days'],
                    'gratuity' => number_format($row['gratuity'], 2, '.', ''),
                    'leave' => number_format($row['leave'], 2, '.', ''),
                    'taken_by' => $actor->id,
                ]);
            }
        });

        $this->audit->record('hr_provisions_snapshot_taken', $actor, 'hr_company', $company->id, null, ['year' => $year, 'month' => $month, 'people' => count($rows)]);

        return count($rows);
    }

    /**
     * Whether the provisions of a month can go to Finance: the month needs its own snapshot and the one of the month
     * before, unless it is the company's first snapshot, whose movement is the whole opening balance. Comparing with
     * an older snapshot across a gap would hand a skipped month's movement to Finance twice.
     *
     * @return array{ready: bool, opening: bool, message: string|null}
     */
    public function handoffStatus(HrCompany $company, int $year, int $month): array
    {
        $current = CarbonImmutable::create($year, $month, 1);

        if (! $this->hasSnapshot($company, $year, $month)) {
            return ['ready' => false, 'opening' => false, 'message' => 'Take the '.$current->format('F Y').' snapshot first. Provisions are left out of the hand-off until it is kept.'];
        }

        $previous = $this->previousSnapshot($company, $year, $month);

        if ($previous === null) {
            return ['ready' => true, 'opening' => true, 'message' => 'This is the first snapshot kept, so the provisions shown are the whole opening balance.'];
        }

        $before = $current->subMonthNoOverflow();

        if ($previous['year'] !== $before->year || $previous['month'] !== $before->month) {
            return ['ready' => false, 'opening' => false, 'message' => 'Take the '.$before->format('F Y').' snapshot first. Provisions are left out of the hand-off until it is kept.'];
        }

        return ['ready' => true, 'opening' => false, 'message' => null];
    }

    /**
     * The movement of provisions in a month by cost centre and currency: the month's snapshot less the snapshot of the
     * month before, or the whole balance when it is the first snapshot. Empty while handoffStatus() is not ready.
     *
     * @return array<string, float> By "cost centre id|currency"; an empty cost centre id for people with none.
     */
    public function movementByCostCentre(HrCompany $company, int $year, int $month): array
    {
        $status = $this->handoffStatus($company, $year, $month);

        if (! $status['ready']) {
            return [];
        }

        $movement = [];

        foreach ($this->snapshotRows($company, $year, $month) as $snapshot) {
            $key = $snapshot->cost_centre_id.'|'.$snapshot->currency;
            $movement[$key] = round(($movement[$key] ?? 0) + $snapshot->total(), 2);
        }

        if (! $status['opening']) {
            $before = CarbonImmutable::create($year, $month, 1)->subMonthNoOverflow();

            foreach ($this->snapshotRows($company, $before->year, $before->month) as $snapshot) {
                $key = $snapshot->cost_centre_id.'|'.$snapshot->currency;
                $movement[$key] = round(($movement[$key] ?? 0) - $snapshot->total(), 2);
            }
        }

        return $movement;
    }

    private function hasSnapshot(HrCompany $company, int $year, int $month): bool
    {
        return HrProvisionSnapshot::query()->where('company_id', $company->id)->where('year', $year)->where('month', $month)->exists();
    }

    /**
     * The people employed by the company at the month end, consultants aside.
     *
     * @return Collection<int, User>
     */
    private function people(HrCompany $company, CarbonImmutable $end): Collection
    {
        return User::query()
            ->where(fn ($query) => $query->whereNull('role')->orWhere('role', '!=', Role::MachineService->value))
            ->whereHas('employeeProfile', fn ($profile) => $profile
                ->where('company_id', $company->id)
                ->where(fn ($type) => $type->whereNull('employment_type')->orWhere('employment_type', '!=', 'consultant'))
                ->where(fn ($joined) => $joined->whereNull('joined_on')->orWhereDate('joined_on', '<=', $end->toDateString()))
                ->where(fn ($left) => $left->whereNull('left_on')->orWhereDate('left_on', '>', $end->toDateString())))
            ->with('employeeProfile')
            ->orderBy('name')
            ->get();
    }

    /**
     * Annual leave unused at a date, the way a final settlement counts it: the yearly days earned day by day from
     * 1 January (or the joining day) to that date, plus the year's approved adjustments, less approved leave taken.
     */
    private function unusedLeaveAt(User $person, CarbonImmutable $joined, CarbonImmutable $asAt): float
    {
        $year = $asAt->year;
        $annual = $this->leave->balance($person, $year)['annual'] ?? null;

        if ($annual === null) {
            return 0.0;
        }

        $yearStart = CarbonImmutable::create($year, 1, 1);
        $from = $joined->greaterThan($yearStart) ? $joined->startOfDay() : $yearStart;
        $served = $asAt->lessThan($from) ? 0 : (int) $from->diffInDays($asAt) + 1;
        $earned = $this->leave->yearlyAnnualDays($person) * $served / $yearStart->daysInYear;

        return max(0.0, floor(($earned + $annual['adjusted'] - $annual['taken']) * 100) / 100);
    }

    /** @return array{year: int, month: int}|null The latest month before this one with a snapshot. */
    private function previousSnapshot(HrCompany $company, int $year, int $month): ?array
    {
        $row = HrProvisionSnapshot::query()
            ->where('company_id', $company->id)
            ->where(fn ($query) => $query->where('year', '<', $year)->orWhere(fn ($same) => $same->where('year', $year)->where('month', '<', $month)))
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->first(['year', 'month']);

        return $row === null ? null : ['year' => $row->year, 'month' => $row->month];
    }

    /** @return Collection<int, HrProvisionSnapshot> By person. */
    private function snapshotRows(HrCompany $company, int $year, int $month): Collection
    {
        return HrProvisionSnapshot::query()->where('company_id', $company->id)->where('year', $year)->where('month', $month)->get()->keyBy('user_id');
    }
}
