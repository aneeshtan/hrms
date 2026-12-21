<?php

namespace App\Hr\Reports;

use App\Audit\AuditLogger;
use App\Hr\Access\HrScopes;
use App\Hr\Access\Scope;
use App\Hr\HrAccess;
use App\Hr\LeaveDesk;
use App\Models\Department;
use App\Models\EmployeeMovement;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrGrade;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The employee master: one row per person with what HR holds about their employment, as at a chosen day and narrowed
 * by company, country, department, grade, how they are engaged and whether they are still employed. Pay and bank
 * details are added only when asked for, and every such run is written to the audit log with its filter and the number
 * of rows, never with the amounts.
 *
 * Only the people the HR person looks after are listed, and pay and bank details only for those whose pay they may
 * read. People are read a chunk at a time, so the report and its CSV file work for the whole group.
 */
final class EmployeeMaster
{
    public const EXPORTED = 'hr_sensitive_exported';

    public const COLUMNS = [
        'employee_no' => 'Employee no.',
        'name' => 'Name',
        'email' => 'Email',
        'company' => 'Company',
        'country' => 'Country',
        'department' => 'Department',
        'grade' => 'Grade',
        'designation' => 'Designation',
        'employment_type' => 'Employment type',
        'manager' => 'Manager',
        'joined_on' => 'Joined on',
        'probation_ends_on' => 'Probation end',
        'left_on' => 'Left on',
        'exit_type' => 'Exit type',
        'nationality' => 'Nationality',
        'date_of_birth' => 'Date of birth',
    ];

    public const SENSITIVE_COLUMNS = [
        'basic' => 'Basic pay',
        'gross' => 'Gross pay',
        'currency' => 'Currency',
        'bank_name' => 'Bank',
        'bank_account' => 'Bank account',
    ];

    public const STATUSES = ['active' => 'Employed', 'left' => 'Left', 'all' => 'Employed and left'];

    /** The class another module may add: a person's place in the organisation as it stood on a past day. */
    private const HISTORY = 'App\\Hr\\Movements\\History';

    /** What the history may say differently from today's file. */
    private const HISTORY_FIELDS = ['company_id', 'grade_id', 'cost_centre_id', 'designation', 'employment_type', 'department_id', 'reports_to_id'];

    /** How many people are read from the database at a time. */
    private const CHUNK = 500;

    public function __construct(
        private readonly Workforce $workforce,
        private readonly AuditLogger $audit,
        private readonly HrScopes $scopes,
    ) {}

    /**
     * @return array<string, string> Column key to heading.
     */
    public function columns(bool $withSensitive): array
    {
        return $withSensitive ? self::COLUMNS + self::SENSITIVE_COLUMNS : self::COLUMNS;
    }

    /**
     * The rows of the report, all at once. HR only; see each() for what is listed.
     *
     * @param  array{as_at?: CarbonImmutable|null, status?: string|null, company_id?: int|string|null, country?: string|null, department_id?: int|string|null, grade_id?: int|string|null, employment_type?: string|null}  $filter
     * @return list<array<string, string>> One row per person, keyed like columns().
     */
    public function rows(array $filter, bool $withSensitive, User $actor): array
    {
        return iterator_to_array($this->each($filter, $withSensitive, $actor), false);
    }

    /**
     * The rows of the report one at a time, read from the database a chunk of people at a time. HR only, and only the
     * people the actor looks after. Pay and bank details are filled in only for the people whose pay the actor may
     * read; for anyone else those cells are left blank.
     *
     * @param  array{as_at?: CarbonImmutable|null, status?: string|null, company_id?: int|string|null, country?: string|null, department_id?: int|string|null, grade_id?: int|string|null, employment_type?: string|null}  $filter
     * @return \Generator<int, array<string, string>>
     */
    public function each(array $filter, bool $withSensitive, User $actor): \Generator
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        $asAt = $filter['as_at'] ?? null;
        $asAt ??= LeaveDesk::today();
        $status = $filter['status'] ?? 'active';
        $past = $asAt->lt(LeaveDesk::today());
        $companies = $this->workforce->companies();
        $grades = $this->workforce->grades();
        $departments = Department::query()->pluck('name', 'id');
        $payScope = $this->scopes->pay($actor);
        $moved = $past ? $this->movedSince($asAt) : [];
        $chunk = [];
        $people = $this->people($filter, $status, $asAt, $past, $actor)->orderBy('users.name')->orderBy('users.id');

        foreach ($people->lazy(self::CHUNK) as $chunkRow) {
            $chunk[] = $chunkRow;

            if (count($chunk) < self::CHUNK) {
                continue;
            }

            yield from $this->rowsOf($chunk, $filter, $asAt, $moved, $withSensitive, $payScope, $companies, $grades, $departments);
            $chunk = [];
        }

        if ($chunk !== []) {
            yield from $this->rowsOf($chunk, $filter, $asAt, $moved, $withSensitive, $payScope, $companies, $grades, $departments);
        }
    }

    /**
     * The ids of the people the report lists, in the actor's scope, employed or gone on the day as asked, and when the
     * day is today narrowed by the filter too. On a past day the filter is checked against where each person stood.
     *
     * @param  array<string, mixed>  $filter
     */
    private function people(array $filter, string $status, CarbonImmutable $asAt, bool $past, User $actor): Builder
    {
        [$employed, $employedBindings] = Workforce::employedSql($asAt);
        [$left, $leftBindings] = Workforce::leftBySql($asAt);
        $query = $this->workforce->within($this->scopes->managed($actor))->staff()->select('users.id');

        match ($status) {
            'left' => $query->whereRaw($left, $leftBindings),
            'all' => $query->where(fn ($either) => $either->whereRaw($employed, $employedBindings)->orWhereRaw($left, $leftBindings)),
            default => $query->whereRaw($employed, $employedBindings),
        };

        if ($past) {
            return $query;
        }

        foreach (['company_id' => 'ep.company_id', 'department_id' => 'users.department_id', 'grade_id' => 'ep.grade_id'] as $field => $column) {
            if (($filter[$field] ?? null) !== null && $filter[$field] !== '') {
                $query->where($column, (int) $filter[$field]);
            }
        }

        if (($filter['country'] ?? null) !== null && $filter['country'] !== '') {
            $query->whereIn('ep.company_id', HrCompany::query()->select('id')->where('country', strtoupper((string) $filter['country'])));
        }

        if (($filter['employment_type'] ?? null) !== null && $filter['employment_type'] !== '') {
            $query->whereRaw("coalesce(ep.employment_type, 'employee') = ?", [$filter['employment_type']]);
        }

        return $query;
    }

    /**
     * The people with a movement that took effect after the day, whose place on that day differs from their file.
     *
     * @return array<int, true>
     */
    private function movedSince(CarbonImmutable $asAt): array
    {
        if (! class_exists(self::HISTORY)) {
            return [];
        }

        return EmployeeMovement::query()
            ->where('status', EmployeeMovement::APPLIED)
            ->whereDate('effective_on', '>', $asAt->toDateString())
            ->distinct()
            ->pluck('user_id')
            ->mapWithKeys(fn (int|string $id): array => [(int) $id => true])
            ->all();
    }

    /**
     * @param  list<object>  $chunk  Rows holding the people's ids.
     * @param  array<string, mixed>  $filter
     * @param  array<int, true>  $moved
     * @param  Collection<int, HrCompany>  $companies
     * @param  Collection<int, HrGrade>  $grades
     * @param  Collection<int, string>  $departments
     * @return list<array<string, string>>
     */
    private function rowsOf(array $chunk, array $filter, CarbonImmutable $asAt, array $moved, bool $withSensitive, Scope $payScope, Collection $companies, Collection $grades, Collection $departments): array
    {
        $people = User::query()
            ->whereIn('id', array_map(fn (object $row): int => (int) $row->id, $chunk))
            ->with(['employeeProfile', 'reportsTo:id,name'])
            ->orderBy('name')
            ->orderBy('id')
            ->get();
        $managerIds = [];
        $kept = [];

        foreach ($people as $person) {
            $file = $person->employeeProfile;
            $place = [
                'company_id' => $file?->company_id,
                'grade_id' => $file?->grade_id,
                'designation' => $file?->designation,
                'employment_type' => $file?->employment_type ?? 'employee',
                'department_id' => $person->department_id,
                'reports_to_id' => $person->reports_to_id,
            ];

            if (isset($moved[$person->id])) {
                $place = $this->placeOn($person, $asAt, $place);
            }

            $place['employment_type'] ??= 'employee';
            $company = $companies->get((int) $place['company_id']);

            if (! $this->matches($filter, $place, $company?->country)) {
                continue;
            }

            $managerIds[] = (int) $place['reports_to_id'];
            $kept[] = [$person, $place, $company];
        }

        $managers = User::query()->whereIn('id', array_unique(array_filter($managerIds)))->pluck('name', 'id');
        $pay = $withSensitive ? $this->payOn(array_map(fn (array $entry): int => $entry[0]->id, array_filter($kept, fn (array $entry): bool => $payScope->covers($entry[0]))), $asAt) : collect();
        $rows = [];

        foreach ($kept as [$person, $place, $company]) {
            $file = $person->employeeProfile;
            $grade = $grades->get((int) $place['grade_id']);
            $leftOn = $file?->left_on;

            $row = [
                'employee_no' => (string) $file?->employee_no,
                'name' => $person->name,
                'email' => $person->email,
                'company' => (string) $company?->name,
                'country' => (string) $company?->country,
                'department' => (string) ($departments[(int) $place['department_id']] ?? ''),
                'grade' => (string) $grade?->code,
                'designation' => (string) $place['designation'],
                'employment_type' => EmployeeProfile::EMPLOYMENT_TYPES[$place['employment_type']] ?? (string) $place['employment_type'],
                'manager' => (string) ($managers[(int) $place['reports_to_id']] ?? ''),
                'joined_on' => (string) $file?->joined_on?->toDateString(),
                'probation_ends_on' => (string) $file?->probation_ends_on?->toDateString(),
                'left_on' => (string) $leftOn?->toDateString(),
                'exit_type' => $leftOn === null ? '' : (EmployeeProfile::EXIT_TYPES[(string) $file->exit_type] ?? (string) $file->exit_type),
                'nationality' => (string) $file?->nationality,
                'date_of_birth' => (string) $file?->date_of_birth?->toDateString(),
            ];

            if ($withSensitive) {
                $seesPay = $payScope->covers($person);
                $current = $seesPay ? $pay->get($person->id) : null;
                $row += [
                    'basic' => $current === null ? '' : number_format($current->amount('basic'), 2, '.', ''),
                    'gross' => $current === null ? '' : number_format($current->gross(), 2, '.', ''),
                    'currency' => (string) $current?->currency,
                    'bank_name' => $seesPay ? (string) $file?->bank_name : '',
                    'bank_account' => $seesPay ? (string) $file?->bank_account : '',
                ];
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Writes to the audit log that pay and bank details were listed: who, with which filter, how many people, and
     * whether on the page or as a download. The details themselves are not written.
     *
     * @param  array<string, mixed>  $filter
     */
    public function noteExported(User $actor, array $filter, int $rows, string $format): void
    {
        $asAt = $filter['as_at'] ?? null;

        $this->audit->record(self::EXPORTED, $actor, 'employee_master', null, null, null, [
            'filter' => array_filter([...$filter, 'as_at' => $asAt instanceof \DateTimeInterface ? $asAt->format('Y-m-d') : $asAt], fn (mixed $value): bool => $value !== null && $value !== ''),
            'rows' => $rows,
            'format' => $format,
            'shown' => ['pay', 'bank'],
        ]);
    }

    /**
     * The report as the text of a CSV file, starting with the mark that makes Excel read it as UTF-8. A cell that a
     * spreadsheet would run as a formula is written as plain text.
     *
     * @param  array<string, string>  $columns
     * @param  list<array<string, string>>  $rows
     */
    public function csv(array $columns, array $rows): string
    {
        $out = fopen('php://temp', 'w+');
        fputcsv($out, array_values($columns), ',', '"', '');

        foreach ($rows as $row) {
            fputcsv($out, array_map(
                fn (string $key): string => preg_match('/^[=+\-@\t\r]/', $row[$key] ?? '') === 1 ? "'".$row[$key] : ($row[$key] ?? ''),
                array_keys($columns),
            ), ',', '"', '');
        }

        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return "\u{FEFF}".$csv;
    }

    /**
     * Writes the report as CSV to an open stream, a row at a time, starting with the mark that makes Excel read it as
     * UTF-8. A cell that a spreadsheet would run as a formula is written as plain text.
     *
     * @param  resource  $out
     * @param  array<string, string>  $columns
     * @param  iterable<array<string, string>>  $rows
     * @return int How many rows were written.
     */
    public function writeCsv($out, array $columns, iterable $rows): int
    {
        fwrite($out, "\u{FEFF}");
        fputcsv($out, array_values($columns), ',', '"', '');
        $count = 0;

        foreach ($rows as $row) {
            fputcsv($out, array_map(
                fn (string $key): string => preg_match('/^[=+\-@\t\r]/', $row[$key] ?? '') === 1 ? "'".$row[$key] : ($row[$key] ?? ''),
                array_keys($columns),
            ), ',', '"', '');
            $count++;
        }

        return $count;
    }

    /**
     * A person's place in the organisation on a past day, when the movement history is installed and knows it.
     *
     * @param  array<string, mixed>  $place
     * @return array<string, mixed>
     */
    private function placeOn(User $person, CarbonImmutable $asAt, array $place): array
    {
        if (! class_exists(self::HISTORY)) {
            return $place;
        }

        $then = app(self::HISTORY)->asAt($person, $asAt);

        foreach (self::HISTORY_FIELDS as $field) {
            if (is_array($then) && array_key_exists($field, $then) && array_key_exists($field, $place)) {
                $place[$field] = $then[$field];
            }
        }

        return $place;
    }

    /**
     * @param  array<string, mixed>  $filter
     * @param  array<string, mixed>  $place
     */
    private function matches(array $filter, array $place, ?string $country): bool
    {
        foreach (['company_id', 'department_id', 'grade_id'] as $field) {
            if (($filter[$field] ?? '') !== '' && $filter[$field] !== null && (int) $filter[$field] !== (int) $place[$field]) {
                return false;
            }
        }

        if (($filter['country'] ?? null) !== null && $filter['country'] !== '' && strtoupper((string) $filter['country']) !== $country) {
            return false;
        }

        return ($filter['employment_type'] ?? null) === null || $filter['employment_type'] === '' || $filter['employment_type'] === $place['employment_type'];
    }

    /**
     * The pay in force on the day for each of the people given.
     *
     * @param  list<int>  $userIds
     * @return Collection<int, EmployeePay> By user id.
     */
    private function payOn(array $userIds, CarbonImmutable $asAt): Collection
    {
        return EmployeePay::query()
            ->whereIn('user_id', $userIds)
            ->whereDate('effective_on', '<=', $asAt->toDateString())
            ->orderBy('effective_on')
            ->orderBy('id')
            ->get()
            ->keyBy('user_id');
    }
}
