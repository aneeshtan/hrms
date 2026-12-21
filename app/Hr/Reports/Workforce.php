<?php

namespace App\Hr\Reports;

use App\Auth\Role;
use App\Hr\Access\HrScopes;
use App\Hr\Access\Scope;
use App\Hr\DocumentKind;
use App\Hr\DocumentKinds;
use App\Hr\LeaveStatus;
use App\Hr\LeaveType;
use App\Models\Department;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrGrade;
use App\Models\HrRequisition;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Every figure on the HR Reports page: who was employed on a day, headcount, joiners and leavers by month, attrition,
 * tenure, leave taken, documents about to expire, monthly pay cost by company, and what a manager sees of their own
 * team.
 *
 * A person counts as employed on a day when they had joined by then and had not yet left: `joined_on` is on or before
 * the day, and `left_on` is empty or on or after it (the last working day is still a day of employment). Someone whose
 * file has no joining date counts as employed while their account is active.
 *
 * The figures are counted in the database, never by loading everyone. They cover the whole group unless narrowed to
 * the people one person may read with forActor() (HR: the people they look after; a country manager: the people their
 * grant opens) or within().
 */
final class Workforce
{
    /** The ways the figures are split. "Company" rolls branches up into their company; "branch" keeps them apart. */
    public const DIMENSIONS = [
        'company' => 'Company',
        'branch' => 'Company or branch',
        'country' => 'Country',
        'department' => 'Department',
        'grade' => 'Grade',
        'employment_type' => 'Employment type',
    ];

    public const NOT_SET = 'Not set';

    /** How far ahead a document's expiry is reported. */
    public const DOCUMENT_DAYS = 60;

    /** How far ahead a manager sees leave and probation dates of their team. */
    public const TEAM_LEAVE_DAYS = 30;

    public const TEAM_PROBATION_DAYS = 60;

    /** How many pay rows are decrypted at a time when pay cost is added up. */
    private const PAY_CHUNK = 500;

    /** Whose figures these are; null is the whole group. */
    private ?Scope $scope = null;

    /** @var Collection<int, HrCompany>|null */
    private ?Collection $companies = null;

    /** @var Collection<int, HrGrade>|null */
    private ?Collection $grades = null;

    /** @var array<int, string>|null */
    private ?array $departmentNames = null;

    /** @var array<string, list<array<string, mixed>>> Rows grouped by a column, remembered per question. */
    private array $grouped = [];

    /** The same figures narrowed to the people this person may read for HR. */
    public function forActor(User $actor): self
    {
        return $this->within(app(HrScopes::class)->visible($actor));
    }

    /** The same figures narrowed to a scope. */
    public function within(Scope $scope): self
    {
        $copy = clone $this;
        $copy->scope = $scope;
        $copy->grouped = [];

        return $copy;
    }

    public function scope(): Scope
    {
        return $this->scope ?? Scope::everyone();
    }

    /** @return Collection<int, HrCompany> Every company and branch by id. */
    public function companies(): Collection
    {
        return $this->companies ??= HrCompany::query()->orderBy('name')->get()->keyBy('id');
    }

    /** @return Collection<int, HrCompany> The companies and branches inside the scope, by id. */
    public function companiesInScope(): Collection
    {
        return $this->companies()->filter(fn (HrCompany $company): bool => $this->scope()->coversCompany($company->id));
    }

    /** @return Collection<int, HrGrade> Every grade by id. */
    public function grades(): Collection
    {
        return $this->grades ??= HrGrade::query()->orderBy('sort_order')->orderBy('code')->get()->keyBy('id');
    }

    public function employedOn(User $person, CarbonInterface $day): bool
    {
        $file = $person->employeeProfile;

        if ($file?->left_on !== null && $file->left_on->lt($day)) {
            return false;
        }

        return $file?->joined_on === null ? (bool) $person->is_active : $file->joined_on->lte($day);
    }

    /** Whether the person had already left by the day: a last working day before it, or a closed account with no dates. */
    public function hadLeftBy(User $person, CarbonInterface $day): bool
    {
        $file = $person->employeeProfile;

        if ($file?->left_on !== null) {
            return $file->left_on->lt($day);
        }

        return $file?->joined_on === null && ! $person->is_active;
    }

    /**
     * Everyone with a staff account in the scope, active or not, joined to their employee file as `ep`. A machine
     * account is never a person.
     */
    public function staff(): Builder
    {
        $query = DB::table('users')
            ->leftJoin('employee_profiles as ep', 'ep.user_id', '=', 'users.id')
            ->where(fn ($people) => $people->whereNull('users.role')->orWhere('users.role', '!=', Role::MachineService->value));

        return $this->scope()->constrainUsers($query, 'users.id');
    }

    /**
     * The SQL condition "employed on the day" over `users` and `ep`, with its bindings.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function employedSql(CarbonInterface $day): array
    {
        return [
            '((ep.joined_on < ? or (ep.joined_on is null and users.is_active = 1)) and (ep.left_on is null or ep.left_on >= ?))',
            [self::dayAfter($day), $day->toDateString()],
        ];
    }

    /**
     * The SQL condition "had left by the day" over `users` and `ep`, with its bindings.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function leftBySql(CarbonInterface $day): array
    {
        return [
            '(ep.left_on < ? or (ep.left_on is null and ep.joined_on is null and users.is_active = 0))',
            [$day->toDateString()],
        ];
    }

    public function headcount(CarbonInterface $day): int
    {
        [$employed, $bindings] = self::employedSql($day);

        return $this->staff()->whereRaw($employed, $bindings)->count();
    }

    /** How many people's joining date falls in the days given, both ends included. */
    public function joinerCount(CarbonInterface $from, CarbonInterface $to): int
    {
        return $this->staff()->where('ep.joined_on', '>=', $from->toDateString())->where('ep.joined_on', '<', self::dayAfter($to))->count();
    }

    /** How many people's last working day falls in the days given, both ends included. */
    public function leaverCount(CarbonInterface $from, CarbonInterface $to): int
    {
        return $this->staff()->where('ep.left_on', '>=', $from->toDateString())->where('ep.left_on', '<', self::dayAfter($to))->count();
    }

    /**
     * The twelve months ending with the month of the given day. The last one stops at that day, not at its month end.
     *
     * @return list<array{key: string, label: string, from: CarbonImmutable, to: CarbonImmutable}>
     */
    public function months(CarbonInterface $asAt, int $count = 12): array
    {
        $asAt = CarbonImmutable::parse($asAt->toDateString(), 'UTC');
        $months = [];

        for ($back = $count - 1; $back >= 0; $back--) {
            $from = $asAt->startOfMonth()->subMonthsNoOverflow($back);
            $end = $from->endOfMonth()->startOfDay();

            $months[] = [
                'key' => $from->format('Y-m'),
                'label' => $from->format('M Y'),
                'from' => $from,
                'to' => $end->gt($asAt) ? $asAt : $end,
            ];
        }

        return $months;
    }

    /**
     * Headcount at the end of each of the last twelve months, with the people who joined and left in it. One query.
     *
     * @return list<array{key: string, label: string, headcount: int, joiners: int, leavers: int}>
     */
    public function monthly(CarbonInterface $asAt): array
    {
        $months = $this->months($asAt);
        $query = $this->staff();

        foreach ($months as $index => $month) {
            [$employed, $bindings] = self::employedSql($month['to']);
            $query->selectRaw('sum(case when '.$employed.' then 1 else 0 end) as h'.$index, $bindings);
            $query->selectRaw('sum(case when ep.joined_on >= ? and ep.joined_on < ? then 1 else 0 end) as j'.$index, [$month['from']->toDateString(), self::dayAfter($month['to'])]);
            $query->selectRaw('sum(case when ep.left_on >= ? and ep.left_on < ? then 1 else 0 end) as l'.$index, [$month['from']->toDateString(), self::dayAfter($month['to'])]);
        }

        $totals = (array) $query->first();

        return array_map(fn (array $month, int $index): array => [
            'key' => $month['key'],
            'label' => $month['label'],
            'headcount' => (int) ($totals['h'.$index] ?? 0),
            'joiners' => (int) ($totals['j'.$index] ?? 0),
            'leavers' => (int) ($totals['l'.$index] ?? 0),
        ], $months, array_keys($months));
    }

    /**
     * The same twelve months split by one of the DIMENSIONS: headcount at each month end, how many joined and left over
     * the twelve months, attrition over them, and the average tenure in years of the people employed on the day.
     *
     * @return array<string, array{headcount: list<int>, joiners: int, leavers: int, attrition: float|null, tenure: float|null, filter: array<string, string>}> By group name, in name order.
     */
    public function monthlyBy(string $dimension, CarbonInterface $asAt): array
    {
        $months = $this->months($asAt);
        $groups = [];

        foreach ($this->groupedRows($this->groupColumn($dimension), $asAt) as $row) {
            [$label, $filter] = $this->labelOf($dimension, $row['group_key']);
            $counts = array_map(fn (int $index): int => (int) $row['h'.$index], array_keys($months));

            if (array_sum($counts) + (int) $row['joined'] + (int) $row['gone'] === 0) {
                continue;
            }

            $group = $groups[$label] ?? ['headcount' => array_fill(0, count($months), 0), 'joiners' => 0, 'leavers' => 0, 'tenure_days' => 0.0, 'tenure_people' => 0, 'filter' => $filter];

            foreach ($counts as $index => $count) {
                $group['headcount'][$index] += $count;
            }

            $group['joiners'] += (int) $row['joined'];
            $group['leavers'] += (int) $row['gone'];
            $group['tenure_days'] += (float) $row['tenure_days'];
            $group['tenure_people'] += (int) $row['tenure_people'];
            $groups[$label] = $group;
        }

        ksort($groups, SORT_NATURAL | SORT_FLAG_CASE);

        return array_map(function (array $group): array {
            $average = array_sum($group['headcount']) / max(1, count($group['headcount']));

            return [
                'headcount' => $group['headcount'],
                'joiners' => $group['joiners'],
                'leavers' => $group['leavers'],
                'attrition' => $average > 0 ? round($group['leavers'] / $average * 100, 1) : null,
                'tenure' => $group['tenure_people'] > 0 ? round($group['tenure_days'] / $group['tenure_people'] / 365.25, 1) : null,
                'filter' => $group['filter'],
            ];
        }, $groups);
    }

    /**
     * Attrition over the last twelve months: the people who left, over the average of the twelve month-end headcounts.
     *
     * @param  list<array{headcount: int, leavers: int}>|null  $monthly  The monthly figures when already counted.
     * @return array{leavers: int, average: float, rate: float|null} The rate is a percentage; null with nobody employed.
     */
    public function attrition(CarbonInterface $asAt, ?array $monthly = null): array
    {
        $monthly ??= $this->monthly($asAt);
        $leavers = array_sum(array_column($monthly, 'leavers'));
        $average = array_sum(array_column($monthly, 'headcount')) / max(1, count($monthly));

        return [
            'leavers' => $leavers,
            'average' => round($average, 1),
            'rate' => $average > 0 ? round($leavers / $average * 100, 1) : null,
        ];
    }

    /**
     * Approved leave starting in a year, in days by kind of leave. Kinds nobody took are left out.
     *
     * @param  list<int>|null  $userIds  Only these people; everyone in the scope when null.
     * @return array<string, float> By the leave kind's label.
     */
    public function leaveTaken(int $year, ?array $userIds = null): array
    {
        $totals = $this->scope()->constrainByUser(LeaveRequest::query()
            ->where('status', LeaveStatus::Approved->value)
            ->whereDate('starts_on', '>=', $year.'-01-01')
            ->whereDate('starts_on', '<=', $year.'-12-31')
            ->when($userIds !== null, fn ($requests) => $requests->whereIn('user_id', $userIds)))
            ->toBase()
            ->selectRaw('type, sum(days) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $taken = [];

        foreach (LeaveType::cases() as $type) {
            if ((float) ($totals[$type->value] ?? 0) > 0) {
                $taken[$type->label()] = (float) $totals[$type->value];
            }
        }

        return $taken;
    }

    /**
     * Documents of people employed on the day that expire within the next sixty days, by kind of document.
     *
     * @return list<array{kind: string, code: string, count: int, earliest: CarbonImmutable}>
     */
    public function expiringDocuments(CarbonInterface $asAt, int $days = self::DOCUMENT_DAYS): array
    {
        [$employed, $bindings] = self::employedSql($asAt);
        $until = CarbonImmutable::parse($asAt->toDateString(), 'UTC')->addDays($days);

        $counts = $this->staff()
            ->join('employee_documents as documents', 'documents.user_id', '=', 'users.id')
            ->whereRaw($employed, $bindings)
            ->where('documents.expires_on', '>=', $asAt->toDateString())
            ->where('documents.expires_on', '<', self::dayAfter($until))
            ->groupBy('documents.kind')
            ->selectRaw('documents.kind as kind, count(*) as total, min(documents.expires_on) as earliest')
            ->get()
            ->keyBy('kind');

        $labels = app(DocumentKinds::class)->labels();
        $order = array_values(array_unique([...array_map(fn (DocumentKind $kind): string => $kind->value, DocumentKind::cases()), ...array_keys($labels)]));
        $byKind = [];

        foreach ($order as $code) {
            $row = $counts->get($code);

            if ($row !== null) {
                $byKind[] = [
                    'kind' => $labels[$code] ?? DocumentKind::tryFrom($code)?->label() ?? $code,
                    'code' => $code,
                    'count' => (int) $row->total,
                    'earliest' => CarbonImmutable::parse($row->earliest, 'UTC')->startOfDay(),
                ];
            }
        }

        return $byKind;
    }

    /**
     * @return array<string, int> Headcount on the day by grade, in the order HR gave the grades.
     */
    public function byGrade(CarbonInterface $asAt): array
    {
        $counts = $this->countsOn('ep.grade_id', $asAt);
        $byGrade = [];

        foreach ($this->grades() as $grade) {
            if (($counts[$grade->id] ?? 0) > 0) {
                $byGrade[$grade->code.' · '.$grade->name] = $counts[$grade->id];
            }
        }

        $known = array_sum($byGrade);
        $total = array_sum($counts);

        return $total > $known ? $byGrade + [self::NOT_SET => $total - $known] : $byGrade;
    }

    /**
     * @return array<string, int> Headcount on the day by how people are engaged.
     */
    public function byEmploymentType(CarbonInterface $asAt): array
    {
        $counts = $this->countsOn("coalesce(ep.employment_type, 'employee')", $asAt);
        $byType = [];

        foreach (EmployeeProfile::EMPLOYMENT_TYPES as $key => $label) {
            if (($counts[$key] ?? 0) > 0) {
                $byType[$label] = $counts[$key];
            }
        }

        return $byType;
    }

    /**
     * The figures at the top of the Reports page for whoever is looking, each counted in one grouped query: headcount
     * by country and by company (branches under their company), joiners and leavers this month and this year,
     * attrition over the last twelve months, people on probation, documents expiring soon and open requisitions.
     *
     * @param  list<array{headcount: int, leavers: int}>|null  $monthly  The monthly figures when already counted.
     * @return array{headcount: int, countries: list<array{country: string, headcount: int, companies: list<array{id: int|null, name: string, headcount: int, branches: list<array{id: int, name: string, headcount: int}>}>}>, joiners_month: int, joiners_year: int, leavers_month: int, leavers_year: int, attrition: array{leavers: int, average: float, rate: float|null}, on_probation: int, documents_expiring: int, open_requisitions: int}
     */
    public function dashboard(CarbonInterface $today, ?array $monthly = null): array
    {
        $today = CarbonImmutable::parse($today->toDateString(), 'UTC');
        $monthStart = $today->startOfMonth()->toDateString();
        $yearStart = $today->startOfYear()->toDateString();
        $tomorrow = self::dayAfter($today);
        [$employed, $bindings] = self::employedSql($today);

        $movement = (array) $this->staff()
            ->selectRaw('sum(case when ep.joined_on >= ? and ep.joined_on < ? then 1 else 0 end) as joiners_month', [$monthStart, $tomorrow])
            ->selectRaw('sum(case when ep.joined_on >= ? and ep.joined_on < ? then 1 else 0 end) as joiners_year', [$yearStart, $tomorrow])
            ->selectRaw('sum(case when ep.left_on >= ? and ep.left_on < ? then 1 else 0 end) as leavers_month', [$monthStart, $tomorrow])
            ->selectRaw('sum(case when ep.left_on >= ? and ep.left_on < ? then 1 else 0 end) as leavers_year', [$yearStart, $tomorrow])
            ->selectRaw('sum(case when '.$employed." and ep.probation_ends_on is not null and (ep.probation_outcome is null or ep.probation_outcome = 'extended') then 1 else 0 end) as on_probation", $bindings)
            ->first();

        $byCompany = $this->countsOn('ep.company_id', $today);

        return [
            'headcount' => array_sum($byCompany),
            'countries' => $this->tree($byCompany),
            'joiners_month' => (int) ($movement['joiners_month'] ?? 0),
            'joiners_year' => (int) ($movement['joiners_year'] ?? 0),
            'leavers_month' => (int) ($movement['leavers_month'] ?? 0),
            'leavers_year' => (int) ($movement['leavers_year'] ?? 0),
            'attrition' => $this->attrition($today, $monthly),
            'on_probation' => (int) ($movement['on_probation'] ?? 0),
            'documents_expiring' => array_sum(array_column($this->expiringDocuments($today), 'count')),
            'open_requisitions' => $this->scope()->constrainByCompany(HrRequisition::query()->where('status', HrRequisition::APPROVED))->count(),
        ];
    }

    /**
     * Monthly pay cost of the people employed on the day, by company or branch and currency: the pay in force on the
     * day, basic, housing, transport and other together. The amounts are encrypted, so they are added up here, a
     * chunk of rows at a time, and only for the companies in the pay scope given. No currency is converted.
     *
     * @return list<array{company_id: int|null, company: string, country: string, currency: string, people: int, total: float}>
     */
    public function payCost(CarbonInterface $asAt, Scope $payScope): array
    {
        if ($payScope->isEmpty()) {
            return [];
        }

        [$employed, $bindings] = self::employedSql($asAt);
        $rows = $payScope->constrainUsers($this->staff())
            ->join('employee_pay as pay', 'pay.user_id', '=', 'users.id')
            ->whereRaw($employed, $bindings)
            ->where('pay.effective_on', '<', self::dayAfter($asAt))
            ->orderBy('pay.user_id')
            ->orderBy('pay.effective_on')
            ->orderBy('pay.id')
            ->select(['pay.id', 'pay.user_id', 'pay.currency', 'pay.basic', 'pay.housing', 'pay.transport', 'pay.other', 'ep.company_id']);

        $totals = [];
        $current = null;
        $add = function (?object $row) use (&$totals): void {
            if ($row === null) {
                return;
            }

            $pay = (new EmployeePay)->setRawAttributes((array) $row, true);
            $key = ($row->company_id ?? 0).'|'.$pay->currency;
            $totals[$key] ??= ['company_id' => $row->company_id === null ? null : (int) $row->company_id, 'currency' => (string) $pay->currency, 'people' => 0, 'total' => 0.0];
            $totals[$key]['people']++;
            $totals[$key]['total'] += $pay->gross();
        };

        foreach ($rows->lazy(self::PAY_CHUNK) as $row) {
            if ($current !== null && $current->user_id !== $row->user_id) {
                $add($current);
            }

            $current = $row;
        }

        $add($current);
        $companies = $this->companies();

        $cost = array_map(fn (array $line): array => [
            'company_id' => $line['company_id'],
            'company' => $line['company_id'] === null ? self::NOT_SET : (string) $companies->get($line['company_id'])?->name,
            'country' => $line['company_id'] === null ? '' : (string) $companies->get($line['company_id'])?->country,
            'currency' => $line['currency'],
            'people' => $line['people'],
            'total' => round($line['total'], 2),
        ], array_values($totals));

        usort($cost, fn (array $a, array $b): int => [$a['country'], $a['company'], $a['currency']] <=> [$b['country'], $b['company'], $b['currency']]);

        return $cost;
    }

    /** The company, country or department a person is counted under. */
    public function groupOf(User $person, string $dimension): string
    {
        $column = match ($dimension) {
            'department' => $person->department_id,
            'grade' => $person->employeeProfile?->grade_id,
            'employment_type' => $person->employeeProfile?->employment_type ?? 'employee',
            default => $person->employeeProfile?->company_id,
        };

        return $this->labelOf($dimension, $column)[0];
    }

    /** Whether anyone with an active account reports to this person. */
    public function hasTeam(User $manager): bool
    {
        return User::query()->where('reports_to_id', $manager->id)->where('is_active', true)->exists();
    }

    /**
     * What a manager sees of their direct reports: how many they are, who is away in the next thirty days, whose
     * probation is about to end, and the days of leave each has taken this year. No pay and nothing personal; the kind
     * of leave is left out.
     *
     * @return array{headcount: int, on_leave: list<array{name: string, period: string}>, probations: list<array{name: string, ends_on: CarbonImmutable}>, leave_taken: list<array{name: string, days: float}>, leave_total: float}
     */
    public function team(User $manager, CarbonInterface $asAt): array
    {
        $today = CarbonImmutable::parse($asAt->toDateString(), 'UTC');
        $reports = User::query()
            ->where('reports_to_id', $manager->id)
            ->where('is_active', true)
            ->with('employeeProfile')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->filter(fn (User $person): bool => $this->employedOn($person, $today))
            ->values();
        $ids = $reports->pluck('id')->all();
        $names = $reports->pluck('name', 'id');

        $away = LeaveRequest::query()
            ->whereIn('user_id', $ids)
            ->where('status', LeaveStatus::Approved->value)
            ->whereDate('starts_on', '<=', $today->addDays(self::TEAM_LEAVE_DAYS)->toDateString())
            ->whereDate('ends_on', '>=', $today->toDateString())
            ->orderBy('starts_on')
            ->get();

        $days = LeaveRequest::query()
            ->whereIn('user_id', $ids)
            ->where('status', LeaveStatus::Approved->value)
            ->whereDate('starts_on', '>=', $today->year.'-01-01')
            ->whereDate('starts_on', '<=', $today->year.'-12-31')
            ->toBase()
            ->selectRaw('user_id, sum(days) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id');

        $probations = $reports
            ->filter(fn (User $person): bool => $person->employeeProfile !== null
                && $person->employeeProfile->probationOpen()
                && $person->employeeProfile->probation_ends_on->lte($today->addDays(self::TEAM_PROBATION_DAYS)))
            ->sortBy(fn (User $person): string => $person->employeeProfile->probation_ends_on->toDateString())
            ->map(fn (User $person): array => ['name' => $person->name, 'ends_on' => $person->employeeProfile->probation_ends_on])
            ->values()
            ->all();

        return [
            'headcount' => $reports->count(),
            'on_leave' => $away->map(fn (LeaveRequest $leave): array => ['name' => (string) ($names[$leave->user_id] ?? ''), 'period' => $leave->period()])->all(),
            'probations' => $probations,
            'leave_taken' => $reports->map(fn (User $person): array => ['name' => $person->name, 'days' => (float) ($days[$person->id] ?? 0)])->all(),
            'leave_total' => (float) $days->sum(),
        ];
    }

    /** The day after, as the text a date column is compared with: "on or before the day" is "before the day after". */
    public static function dayAfter(CarbonInterface $day): string
    {
        return CarbonImmutable::parse($day->toDateString(), 'UTC')->addDay()->toDateString();
    }

    /**
     * Headcount on the day by the value of a column.
     *
     * @return array<int|string, int>
     */
    private function countsOn(string $column, CarbonInterface $day): array
    {
        [$employed, $bindings] = self::employedSql($day);

        return $this->staff()
            ->whereRaw($employed, $bindings)
            ->selectRaw($column.' as group_key, count(*) as total')
            ->groupByRaw($column)
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) ($row->group_key ?? '') => (int) $row->total])
            ->all();
    }

    /**
     * One row per value of the column with the twelve month-end headcounts, joiners and leavers over the twelve
     * months, and the days of service of the people employed on the day.
     *
     * @return list<array<string, mixed>>
     */
    private function groupedRows(string $column, CarbonInterface $asAt): array
    {
        $key = $column.'|'.$asAt->toDateString();

        if (isset($this->grouped[$key])) {
            return $this->grouped[$key];
        }

        $months = $this->months($asAt);
        $query = $this->staff()->selectRaw($column.' as group_key')->groupByRaw($column);

        foreach ($months as $index => $month) {
            [$employed, $bindings] = self::employedSql($month['to']);
            $query->selectRaw('sum(case when '.$employed.' then 1 else 0 end) as h'.$index, $bindings);
        }

        [$employedNow, $nowBindings] = self::employedSql($asAt);
        $window = [$months[0]['from']->toDateString(), self::dayAfter($months[count($months) - 1]['to'])];
        $daysServed = DB::connection()->getDriverName() === 'sqlite'
            ? '(julianday(?) - julianday(ep.joined_on))'
            : 'datediff(?, ep.joined_on)';

        $query->selectRaw('sum(case when ep.joined_on >= ? and ep.joined_on < ? then 1 else 0 end) as joined', $window)
            ->selectRaw('sum(case when ep.left_on >= ? and ep.left_on < ? then 1 else 0 end) as gone', $window)
            ->selectRaw('sum(case when '.$employedNow.' and ep.joined_on is not null then '.$daysServed.' else 0 end) as tenure_days', [...$nowBindings, $asAt->toDateString()])
            ->selectRaw('sum(case when '.$employedNow.' and ep.joined_on is not null then 1 else 0 end) as tenure_people', $nowBindings);

        return $this->grouped[$key] = $query->get()->map(fn (object $row): array => (array) $row)->all();
    }

    private function groupColumn(string $dimension): string
    {
        return match ($dimension) {
            'department' => 'users.department_id',
            'grade' => 'ep.grade_id',
            'employment_type' => "coalesce(ep.employment_type, 'employee')",
            default => 'ep.company_id',
        };
    }

    /**
     * The name a group is shown under and the people directory filter that lists its people.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function labelOf(string $dimension, mixed $key): array
    {
        if ($key === null || $key === '') {
            return [self::NOT_SET, []];
        }

        if (in_array($dimension, ['company', 'branch', 'country'], true)) {
            $company = $this->companies()->get((int) $key);

            if ($company === null) {
                return [self::NOT_SET, []];
            }

            return match ($dimension) {
                'country' => [$company->country, ['country' => $company->country]],
                'company' => [$this->topOf($company)->name, ['company' => (string) $this->topOf($company)->id]],
                default => [$company->name, ['company' => (string) $company->id]],
            };
        }

        return match ($dimension) {
            'department' => [$this->departments()[(int) $key] ?? self::NOT_SET, []],
            'grade' => [($grade = $this->grades()->get((int) $key)) === null ? self::NOT_SET : $grade->code.' · '.$grade->name, []],
            default => [EmployeeProfile::EMPLOYMENT_TYPES[$key] ?? (string) $key, []],
        };
    }

    /** The company a branch belongs to, however deep; a company is its own. */
    private function topOf(HrCompany $company): HrCompany
    {
        $seen = [];

        while ($company->parent_id !== null && ! in_array($company->id, $seen, true) && $this->companies()->has($company->parent_id)) {
            $seen[] = $company->id;
            $company = $this->companies()->get($company->parent_id);
        }

        return $company;
    }

    /** @return array<int, string> */
    private function departments(): array
    {
        return $this->departmentNames ??= Department::query()->pluck('name', 'id')->all();
    }

    /**
     * Headcount by company and branch arranged as countries, then companies, then their branches.
     *
     * @param  array<int|string, int>  $byCompany
     * @return list<array{country: string, headcount: int, companies: list<array{id: int|null, name: string, headcount: int, branches: list<array{id: int, name: string, headcount: int}>}>}>
     */
    private function tree(array $byCompany): array
    {
        $countries = [];

        foreach ($byCompany as $companyId => $count) {
            $company = $companyId === '' ? null : $this->companies()->get((int) $companyId);

            if ($company === null) {
                $countries[self::NOT_SET]['companies'][''] ??= ['id' => null, 'name' => self::NOT_SET, 'headcount' => 0, 'branches' => []];
                $countries[self::NOT_SET]['companies']['']['headcount'] += $count;

                continue;
            }

            $top = $this->topOf($company);
            $countries[$top->country]['companies'][$top->id] ??= ['id' => $top->id, 'name' => $top->name, 'headcount' => 0, 'branches' => []];
            $countries[$top->country]['companies'][$top->id]['headcount'] += $count;

            if ($top->id !== $company->id) {
                $countries[$top->country]['companies'][$top->id]['branches'][] = ['id' => $company->id, 'name' => $company->name, 'headcount' => $count];
            }
        }

        ksort($countries, SORT_NATURAL);

        return array_map(fn (string $country, array $entry): array => [
            'country' => $country,
            'headcount' => array_sum(array_column($entry['companies'], 'headcount')),
            'companies' => collect($entry['companies'])->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
                ->map(function (array $company): array {
                    usort($company['branches'], fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

                    return $company;
                })->values()->all(),
        ], array_keys($countries), array_values($countries));
    }
}
