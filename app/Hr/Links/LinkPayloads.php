<?php

namespace App\Hr\Links;

use App\Auth\Role;
use App\Hr\Access\Scope;
use App\Hr\Attendance\AttendanceBook;
use App\Hr\Attendance\DayStatus;
use App\Hr\LeaveDesk;
use App\Hr\Reports\Workforce;
use App\Models\Department;
use App\Models\EmployeeDocument;
use App\Models\EmployeeMovement;
use App\Models\EmployeePay;
use App\Models\HrAttendanceDay;
use App\Models\HrCompany;
use App\Models\HrPayrollRun;
use App\Models\HrPayrollRunLine;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What a subsidiary sends its head office, record by record, and only what each sharing switch names:
 *
 * - organisation: countries, companies and branches (name, parent, country, city, currency, active) and departments
 *   (name, active);
 * - figures: per company or branch and month, headcount at month end, joiners, leavers, and for the latest month the
 *   attrition over twelve months and the absence and late rates over thirty days, counted by the same code as the
 *   Reports page (Workforce, AttendanceBook);
 * - directory: per person their id here, name, work email, job title, company, branch, department, grade, manager's id,
 *   joining and leaving dates and status. Never a personal phone, address, date of birth, nationality, document, bank
 *   detail or national id;
 * - leave: each request's kind, dates, days and status (never the reason or an attachment), and each person's balance
 *   per kind this year; attendance: each person's status and hours per day (never a location or the scanner's notes);
 * - pay, only when both installs agreed: each person's current pay components with the currency, and per approved
 *   payroll run its gross, deductions and net per currency.
 *
 * A transfer sends one person's file for setting them up at the receiving install (transferPerson).
 */
class LinkPayloads
{
    /** Per sharing switch, in plain words: what leaves this install when it is on, and what never does. */
    public const EXPLAINED = [
        'share_org' => [
            'sends' => 'Countries; companies and branches with their name, parent, country, city, currency and whether active; departments by name. Per company and month: headcount, joiners and leavers, and for the latest month attrition and the absence and late rates.',
            'never' => 'No names of people, no addresses of offices beyond the city, no budgets or cost centres.',
        ],
        'share_directory' => [
            'sends' => 'For each person: an id, name, work email, job title, company, branch, department, grade, manager, joining and leaving dates, and whether active or left.',
            'never' => 'No personal phone, home address, date of birth, nationality, gender, documents, bank details, national or passport numbers, pay or performance.',
        ],
        'share_leave' => [
            'sends' => 'Each leave request\'s kind, dates, days and status; each person\'s leave balance by kind this year; each person\'s attendance per day as a status and hours worked.',
            'never' => 'No reason for leave, no attachments or medical notes, no clock-in locations, no scanner notes or explanations.',
        ],
        'share_pay' => [
            'sends' => 'Only when the head office also accepts pay: each person\'s current pay components (basic, housing, transport, other) with the currency, and for each approved payroll run its gross, deductions and net per currency.',
            'never' => 'No bank details, payslips, loans, one-off items or individual payroll lines.',
        ],
    ];

    /** How many days of attendance a full sync sends. */
    public const ATTENDANCE_DAYS = 31;

    /** How far back a change to attendance is still sent. */
    public const ATTENDANCE_CHANGES_DAYS = 62;

    private const PEOPLE_CHUNK = 200;

    /** The statuses that count as a working day for the absence and late rates (as on the Reports dashboard). */
    private const COUNTED = [DayStatus::PRESENT, DayStatus::LATE, DayStatus::LEFT_EARLY, DayStatus::MISSING_OUT, DayStatus::ABSENT, DayStatus::EXPLAINED];

    /** The attendance statuses sent; any other day (a weekend, a day not yet come) is left out. */
    public const ATTENDANCE_STATUSES = [DayStatus::PRESENT, DayStatus::LATE, DayStatus::LEFT_EARLY, DayStatus::MISSING_OUT, DayStatus::ABSENT, DayStatus::EXPLAINED, DayStatus::LEAVE];

    /** @var Collection<int, HrCompany>|null */
    private ?Collection $companies = null;

    public function __construct(
        private readonly Workforce $workforce,
        private readonly LeaveDesk $desk,
        private readonly AttendanceBook $book,
    ) {}

    /** @return list<array<string, mixed>> */
    public function organisation(): array
    {
        $records = [];
        $companies = $this->companies();

        foreach ($companies->pluck('country')->filter()->unique()->sort() as $country) {
            $records[] = ['kind' => 'country', 'id' => (string) $country, 'name' => (string) $country, 'country' => (string) $country, 'active' => true];
        }

        foreach ($companies as $company) {
            $records[] = [
                'kind' => 'company',
                'id' => (string) $company->id,
                'parent_id' => $company->parent_id === null ? null : (string) $company->parent_id,
                'name' => mb_substr((string) $company->name, 0, 160),
                'country' => $company->country ? strtoupper((string) $company->country) : null,
                'city' => $company->city ? mb_substr((string) $company->city, 0, 120) : null,
                'currency' => $company->currency ? strtoupper((string) $company->currency) : null,
                'branch' => $company->kind === 'branch',
                'active' => (bool) $company->is_active,
            ];
        }

        foreach (Department::query()->orderBy('id')->get(['id', 'name', 'archived_at']) as $department) {
            $records[] = ['kind' => 'department', 'id' => (string) $department->id, 'name' => mb_substr((string) $department->name, 0, 160), 'active' => $department->archived_at === null];
        }

        return $records;
    }

    /**
     * Twelve months of figures per company or branch, counting each person under the company on their file. People
     * with no company on their file are counted under "none".
     *
     * @return list<array<string, mixed>>
     */
    public function figures(CarbonImmutable $today): array
    {
        $records = [];
        $ids = $this->companies()->keys()->map(fn ($id): int => (int) $id)->all();
        $totals = $this->workforce->within(Scope::everyone())->monthly($today);
        $remaining = array_map(fn (array $month): array => $month, $totals);

        foreach ($ids as $id) {
            $monthly = $this->workforce->within(new Scope(false, [$id]))->monthly($today);

            foreach ($monthly as $index => $month) {
                foreach (['headcount', 'joiners', 'leavers'] as $figure) {
                    $remaining[$index][$figure] -= $month[$figure];
                }
            }

            array_push($records, ...$this->figureRows((string) $id, $monthly, $this->companyPeople([$id], $today), $today));
        }

        return [...$records, ...$this->figureRows('none', $remaining, null, $today)];
    }

    /**
     * Absence and late rates over the last thirty days for some people, counted as the Reports dashboard counts them.
     *
     * @param  list<int>  $ids
     * @return array{days: int, absent: int, late: int, absent_rate: float|null, late_rate: float|null}
     */
    public function attendanceRates(array $ids, CarbonImmutable $today): array
    {
        $counts = ['days' => 0, 'absent' => 0, 'late' => 0];
        $from = $today->subDays(29);

        foreach (array_chunk($ids, self::PEOPLE_CHUNK) as $chunk) {
            $people = User::query()->whereIn('id', $chunk)->with('employeeProfile.grade')->get();

            foreach ($this->book->grid($people, $from, $today) as $days) {
                foreach ($days as $day) {
                    if (in_array($day->status, self::COUNTED, true)) {
                        $counts['days']++;
                        $counts['absent'] += $day->status === DayStatus::ABSENT ? 1 : 0;
                        $counts['late'] += $day->status === DayStatus::LATE ? 1 : 0;
                    }
                }
            }
        }

        return $counts + [
            'absent_rate' => $counts['days'] > 0 ? round($counts['absent'] / $counts['days'] * 100, 1) : null,
            'late_rate' => $counts['days'] > 0 ? round($counts['late'] / $counts['days'] * 100, 1) : null,
        ];
    }

    /**
     * The directory, everyone or only the people changed since a time, a chunk at a time.
     *
     * @return Generator<int, list<array<string, mixed>>>
     */
    public function directory(?CarbonImmutable $since, int $chunk): Generator
    {
        $people = $this->people()->with(['employeeProfile.grade:id,code,name']);

        if ($since !== null) {
            $people->where(fn (Builder $query) => $query->where('users.updated_at', '>=', $since)
                ->orWhereHas('employeeProfile', fn (Builder $profile) => $profile->where('updated_at', '>=', $since)));
        }

        foreach ($people->lazyById($chunk, 'users.id', 'id')->chunk($chunk) as $batch) {
            yield $batch->map(fn (User $person): array => $this->directoryRecord($person))->values()->all();
        }
    }

    /** @return array<string, mixed> */
    public function directoryRecord(User $person): array
    {
        $profile = $person->employeeProfile;
        [$company, $branch] = $this->companyAndBranch($profile?->company_id);

        return [
            'id' => (string) $person->id,
            'name' => mb_substr((string) $person->name, 0, 160),
            'work_email' => mb_substr((string) ($profile?->work_email ?: $person->email), 0, 191) ?: null,
            'job_title' => $profile?->designation ? mb_substr((string) $profile->designation, 0, 160) : null,
            'company_id' => $company,
            'branch_id' => $branch,
            'department_id' => $person->department_id === null ? null : (string) $person->department_id,
            'grade' => $profile?->grade === null ? null : mb_substr((string) ($profile->grade->name ?: $profile->grade->code), 0, 80),
            'manager_id' => $person->reports_to_id === null ? null : (string) $person->reports_to_id,
            'joined_on' => $profile?->joined_on?->toDateString(),
            'left_on' => $profile?->left_on?->toDateString(),
            'status' => $profile?->left_on !== null ? 'left' : ($person->is_active ? 'active' : 'inactive'),
        ];
    }

    /**
     * Leave requests, every one or those changed since a time.
     *
     * @return Generator<int, list<array<string, mixed>>>
     */
    public function leave(?CarbonImmutable $since, int $chunk): Generator
    {
        $requests = LeaveRequest::query()->whereIn('user_id', $this->people()->select('users.id'));

        if ($since !== null) {
            $requests->where('updated_at', '>=', $since);
        }

        foreach ($requests->lazyById($chunk)->chunk($chunk) as $batch) {
            yield $batch->map(fn (LeaveRequest $leave): array => [
                'id' => (string) $leave->id,
                'person_id' => (string) $leave->user_id,
                'kind' => mb_substr($leave->type->label(), 0, 80),
                'starts_on' => $leave->starts_on->toDateString(),
                'ends_on' => $leave->ends_on->toDateString(),
                'days' => round((float) $leave->days, 1),
                'status' => $leave->status->value,
            ])->values()->all();
        }
    }

    /**
     * This year's leave balances by kind, for everyone active or only some people.
     *
     * @param  list<int>|null  $ids
     * @return Generator<int, list<array<string, mixed>>>
     */
    public function balances(?array $ids, int $chunk, int $year): Generator
    {
        $people = $this->people()->where('is_active', true)->with('employeeProfile');

        if ($ids !== null) {
            $people->whereIn('users.id', $ids === [] ? [0] : $ids);
        }

        $records = [];

        foreach ($people->lazyById(self::PEOPLE_CHUNK, 'users.id', 'id') as $person) {
            foreach ($this->desk->balance($person, $year) as $key => $balance) {
                $records[] = [
                    'person_id' => (string) $person->id,
                    'year' => $year,
                    'kind_key' => mb_substr((string) $key, 0, 60),
                    'kind' => mb_substr((string) $balance['label'], 0, 80),
                    'allowance' => round((float) $balance['allowance'], 1),
                    'taken' => round((float) $balance['taken'], 1),
                    'left' => round((float) $balance['left'], 1),
                ];

                if (count($records) >= $chunk) {
                    yield $records;
                    $records = [];
                }
            }
        }

        if ($records !== []) {
            yield $records;
        }
    }

    /**
     * Attendance per person and day: the last ATTENDANCE_DAYS days for everyone active, or only the days the scanner
     * or a clock changed since a time.
     *
     * @return Generator<int, list<array<string, mixed>>>
     */
    public function attendance(?CarbonImmutable $since, int $chunk, CarbonImmutable $today): Generator
    {
        $records = [];

        if ($since === null) {
            $from = $today->subDays(self::ATTENDANCE_DAYS - 1);
            $ids = $this->people()->where('is_active', true)->pluck('users.id')->map(fn ($id): int => (int) $id)->all();
            $wanted = null;
        } else {
            $changed = HrAttendanceDay::query()
                ->where('updated_at', '>=', $since)
                ->whereDate('work_date', '>=', $today->subDays(self::ATTENDANCE_CHANGES_DAYS)->toDateString())
                ->whereIn('user_id', $this->people()->select('users.id'))
                ->get(['user_id', 'work_date']);

            if ($changed->isEmpty()) {
                return;
            }

            $ids = $changed->pluck('user_id')->unique()->map(fn ($id): int => (int) $id)->values()->all();
            $from = CarbonImmutable::parse((string) $changed->min(fn (HrAttendanceDay $day): string => $day->work_date->toDateString()), 'UTC');
            $wanted = $changed->mapWithKeys(fn (HrAttendanceDay $day): array => [$day->user_id.'|'.$day->work_date->toDateString() => true])->all();
        }

        foreach (array_chunk($ids, self::PEOPLE_CHUNK) as $idChunk) {
            $people = User::query()->whereIn('id', $idChunk)->with('employeeProfile.grade')->get();
            $hours = HrAttendanceDay::query()->whereIn('user_id', $idChunk)
                ->whereDate('work_date', '>=', $from->toDateString())->whereDate('work_date', '<=', $today->toDateString())
                ->get(['user_id', 'work_date', 'total_minutes'])
                ->mapWithKeys(fn (HrAttendanceDay $day): array => [$day->user_id.'|'.$day->work_date->toDateString() => $day->total_minutes]);

            foreach ($this->book->grid($people, $from, $today) as $userId => $days) {
                foreach ($days as $date => $day) {
                    $key = $userId.'|'.$date;

                    if (! in_array($day->status, self::ATTENDANCE_STATUSES, true) || ($wanted !== null && ! isset($wanted[$key]))) {
                        continue;
                    }

                    $minutes = $hours->get($key);
                    $records[] = [
                        'person_id' => (string) $userId,
                        'date' => $date,
                        'status' => $day->status,
                        'hours' => $minutes === null ? null : round(max(0, (int) $minutes) / 60, 2),
                    ];

                    if (count($records) >= $chunk) {
                        yield $records;
                        $records = [];
                    }
                }
            }
        }

        if ($records !== []) {
            yield $records;
        }
    }

    /**
     * Each person's current pay components.
     *
     * @return Generator<int, list<array<string, mixed>>>
     */
    public function payComponents(?CarbonImmutable $since, int $chunk, CarbonImmutable $today): Generator
    {
        $people = $this->people()->where('is_active', true);

        if ($since !== null) {
            $people->whereIn('users.id', EmployeePay::query()->where('updated_at', '>=', $since)->select('user_id'));
        }

        foreach ($people->lazyById($chunk, 'users.id', 'id')->chunk($chunk) as $batch) {
            $current = EmployeePay::query()->whereIn('user_id', $batch->pluck('id'))
                ->whereDate('effective_on', '<=', $today->toDateString())
                ->orderByDesc('effective_on')->orderByDesc('id')->get()
                ->unique('user_id');

            $records = $current->map(fn (EmployeePay $pay): array => self::payRecord($pay))->values()->all();

            if ($records !== []) {
                yield $records;
            }
        }
    }

    /** @return array<string, mixed> */
    public static function payRecord(EmployeePay $pay): array
    {
        return [
            'person_id' => (string) $pay->user_id,
            'currency' => strtoupper((string) ($pay->currency ?: 'USD')),
            'basic' => round($pay->amount('basic'), 2),
            'housing' => round($pay->amount('housing'), 2),
            'transport' => round($pay->amount('transport'), 2),
            'other' => round($pay->amount('other'), 2),
        ];
    }

    /**
     * The totals of every approved payroll run of the last two years, per currency.
     *
     * @return list<array<string, mixed>>
     */
    public function payRuns(CarbonImmutable $today): array
    {
        $records = [];
        $runs = HrPayrollRun::query()
            ->whereIn('status', [HrPayrollRun::CHECKED, HrPayrollRun::SENT, HrPayrollRun::LOCKED])
            ->where('year', '>=', $today->year - 1)
            ->orderBy('id')
            ->get(['id', 'company_id', 'year', 'month', 'title']);

        foreach ($runs as $run) {
            $totals = [];

            foreach (HrPayrollRunLine::query()->where('run_id', $run->id)->cursor() as $line) {
                $currency = strtoupper((string) ($line->currency ?: 'USD'));
                $gross = $line->amount('gross');
                $net = $line->net_pay === null ? $gross : $line->amount('net_pay');
                $totals[$currency] ??= ['people' => 0, 'gross' => 0.0, 'net' => 0.0];
                $totals[$currency]['people']++;
                $totals[$currency]['gross'] += $gross;
                $totals[$currency]['net'] += $net;
            }

            foreach ($totals as $currency => $total) {
                $records[] = [
                    'id' => $run->id.'-'.$currency,
                    'company_id' => $run->company_id === null ? null : (string) $run->company_id,
                    'year' => (int) $run->year,
                    'month' => (int) $run->month,
                    'currency' => $currency,
                    'people' => $total['people'],
                    'gross' => round($total['gross'], 2),
                    'deductions' => round(max(0.0, $total['gross'] - $total['net']), 2),
                    'net' => round($total['net'], 2),
                ];
            }
        }

        return $records;
    }

    /**
     * What travels with a person moving to another install: who they are, how to reach them, a summary of their job
     * history, the date they joined the group, their leave balances to open with, the documents on file (as a list,
     * never the files or their numbers) and, only when pay crosses the link, their current pay components.
     *
     * @return array<string, mixed>
     */
    public function transferPerson(User $person, bool $withPay, CarbonImmutable $today): array
    {
        $person->loadMissing('employeeProfile.grade');
        $profile = $person->employeeProfile;
        $pay = $withPay ? EmployeePay::query()->where('user_id', $person->id)->whereDate('effective_on', '<=', $today->toDateString())->orderByDesc('effective_on')->orderByDesc('id')->first() : null;

        return [
            'person' => [
                'name' => mb_substr((string) $person->name, 0, 160),
                'work_email' => mb_strtolower(mb_substr((string) ($profile?->work_email ?: $person->email), 0, 191)),
                'job_title' => $profile?->designation ? mb_substr((string) $profile->designation, 0, 160) : null,
                'grade' => $profile?->grade === null ? null : mb_substr((string) ($profile->grade->name ?: $profile->grade->code), 0, 80),
                'employment_type' => $profile?->employment_type ? mb_substr((string) $profile->employment_type, 0, 30) : null,
                'employee_no' => $profile?->employee_no ? mb_substr((string) $profile->employee_no, 0, 40) : null,
                'joined_group_on' => $profile?->joined_on?->toDateString(),
                'date_of_birth' => $profile?->date_of_birth?->toDateString(),
                'nationality' => $profile?->nationality ? mb_substr((string) $profile->nationality, 0, 60) : null,
                'gender' => $profile?->gender ? mb_substr((string) $profile->gender, 0, 20) : null,
                'personal_phone' => $profile?->personal_phone ? mb_substr((string) $profile->personal_phone, 0, 40) : null,
                'emergency_contact' => $profile?->emergency_contact ? mb_substr((string) $profile->emergency_contact, 0, 300) : null,
            ],
            'history' => EmployeeMovement::query()->where('user_id', $person->id)->where('status', EmployeeMovement::APPLIED)
                ->orderByDesc('effective_on')->limit(20)->get(['kind', 'effective_on'])
                ->map(fn (EmployeeMovement $movement): array => ['date' => $movement->effective_on->toDateString(), 'kind' => mb_substr((string) $movement->kind, 0, 40)])
                ->values()->all(),
            'balances' => collect($this->desk->balance($person, $today->year))
                ->map(fn (array $balance, string $key): array => ['key' => mb_substr($key, 0, 60), 'label' => mb_substr((string) $balance['label'], 0, 80), 'left' => round((float) $balance['left'], 1)])
                ->values()->all(),
            'documents' => EmployeeDocument::query()->where('user_id', $person->id)->orderBy('kind')->limit(50)->get(['kind', 'expires_on'])
                ->map(fn (EmployeeDocument $document): array => ['kind' => mb_substr((string) $document->kind, 0, 60), 'expires_on' => $document->expires_on?->toDateString()])
                ->values()->all(),
            'pay' => $pay === null ? null : array_diff_key(self::payRecord($pay), ['person_id' => true]),
        ];
    }

    /** Everyone with a staff account, machine accounts never. @return Builder<User> */
    public function people(): Builder
    {
        return User::query()->where(fn (Builder $people) => $people->whereNull('role')->orWhereNotIn('role', self::machineRoles()));
    }

    /**
     * The roles of machine accounts, which are never people and never leave this install.
     *
     * @return list<string>
     */
    public static function machineRoles(): array
    {
        return array_values(array_map(fn (Role $role): string => $role->value, array_filter(Role::cases(), fn (Role $role): bool => $role->isMachine())));
    }

    /** @return Collection<int, HrCompany> */
    private function companies(): Collection
    {
        return $this->companies ??= HrCompany::query()->orderBy('id')->get(['id', 'name', 'kind', 'parent_id', 'country', 'city', 'currency', 'is_active'])->keyBy('id');
    }

    /**
     * The person's company and, when their file names a branch, that branch, as ids.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function companyAndBranch(?int $companyId): array
    {
        $unit = $companyId === null ? null : $this->companies()->get($companyId);

        if ($unit === null) {
            return [$companyId === null ? null : (string) $companyId, null];
        }

        if ($unit->kind !== 'branch') {
            return [(string) $unit->id, null];
        }

        $top = $unit;
        $guard = 0;

        while ($top->kind === 'branch' && $top->parent_id !== null && $guard++ < 10) {
            $top = $this->companies()->get($top->parent_id) ?? $top;
        }

        return [(string) $top->id, (string) $unit->id];
    }

    /** @return list<int> The people on a company's files employed today. */
    private function companyPeople(array $companyIds, CarbonImmutable $today): array
    {
        [$employed, $bindings] = Workforce::employedSql($today);

        return $this->workforce->within(new Scope(false, $companyIds))->staff()
            ->whereRaw($employed, $bindings)->where('users.is_active', true)
            ->pluck('users.id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * @param  list<array{key: string, headcount: int, joiners: int, leavers: int}>  $monthly
     * @param  list<int>|null  $people  The people employed today, for the latest month's attendance rates.
     * @return list<array<string, mixed>>
     */
    private function figureRows(string $companyId, array $monthly, ?array $people, CarbonImmutable $today): array
    {
        if (array_sum(array_column($monthly, 'headcount')) + array_sum(array_column($monthly, 'joiners')) + array_sum(array_column($monthly, 'leavers')) <= 0) {
            return [];
        }

        $attrition = $this->workforce->attrition($today, $monthly);
        $rates = $people === null || $people === [] ? null : $this->attendanceRates($people, $today);
        $last = count($monthly) - 1;

        return array_map(fn (array $month, int $index): array => [
            'company_id' => $companyId,
            'month' => $month['key'],
            'headcount' => max(0, (int) $month['headcount']),
            'joiners' => max(0, (int) $month['joiners']),
            'leavers' => max(0, (int) $month['leavers']),
            'attrition' => $index === $last ? $attrition['rate'] : null,
            'absence_rate' => $index === $last ? $rates['absent_rate'] ?? null : null,
            'late_rate' => $index === $last ? $rates['late_rate'] ?? null : null,
        ], $monthly, array_keys($monthly));
    }
}
