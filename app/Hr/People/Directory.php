<?php

namespace App\Hr\People;

use App\Auth\Role;
use App\Hr\Access\HrScopes;
use App\Hr\Access\Scope;
use App\Hr\LeaveDesk;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The people directory: everyone an HR person looks after, or a country manager reads, found and filtered in the
 * database a page at a time, so it works the same for twenty people or two thousand. Nothing here works out a leave
 * balance or reads pay. The same search feeds the person picker used across the People area.
 */
final class Directory
{
    /** Rows on one page of the directory. */
    public const PER_PAGE = 50;

    /** The most people the person picker offers for one search. */
    public const PICKER_LIMIT = 20;

    /** The statuses the directory filters by. "active" is everyone on staff today. */
    public const STATUSES = [
        'active' => 'On staff',
        'probation' => 'On probation',
        'leaving' => 'Leaving',
        'left' => 'Left',
        'all' => 'Everyone',
    ];

    /** Lists the Reports dashboard links to, beside the statuses above: each is one of its figures, opened as people. */
    public const REPORT_LISTS = [
        'joined_month' => 'Joined this month',
        'joined_year' => 'Joined this year',
        'left_month' => 'Left this month',
        'left_year' => 'Left this year',
        'documents_expiring' => 'A document expires within 60 days',
    ];

    public const SORTS = ['name' => 'Name', 'joined' => 'Joined, newest first'];

    /** Who a picker may offer: the people the caller does HR for, those they read, or any colleague (names only). */
    public const PICKER_SCOPES = ['managed', 'visible', 'all'];

    public function __construct(private readonly HrScopes $scopes) {}

    /** Whether the person may open the directory: they do HR for someone, or read people through a viewer grant. */
    public function canOpen(User $actor): bool
    {
        return $this->scopes->isHr($actor) || $this->scopes->isViewer($actor);
    }

    /** The people the directory lists for this person: those they do HR for, else those a viewer grant opens. */
    public function scopeFor(User $actor): Scope
    {
        return $this->scopes->isHr($actor) ? $this->scopes->managed($actor) : $this->scopes->visible($actor);
    }

    /**
     * The companies and branches the person may filter by.
     *
     * @return Collection<int, HrCompany>
     */
    public function companies(User $actor): Collection
    {
        return $this->scopes->companiesFor($actor, managedOnly: $this->scopes->isHr($actor));
    }

    /**
     * Reads the filters from the address, dropping anything the person may not choose.
     *
     * @param  array<string, mixed>  $input
     * @return array{q: string, country: string|null, company_id: int|null, department_id: int|null, grade_id: int|null, employment_type: string|null, status: string, manager_id: int|null, sort: string}
     */
    public function filters(User $actor, array $input): array
    {
        $companies = $this->companies($actor);
        $text = fn (string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        $number = fn (string $key): ?int => is_numeric($input[$key] ?? null) && (int) $input[$key] > 0 ? (int) $input[$key] : null;
        $country = strtoupper($text('country'));
        $companyId = $number('company_id') ?? $number('company');

        return [
            'q' => Str::limit($text('q'), 100, ''),
            'country' => $companies->contains('country', $country) ? $country : null,
            'company_id' => $companies->contains('id', $companyId) ? $companyId : null,
            'department_id' => $number('department_id'),
            'grade_id' => $number('grade_id'),
            'employment_type' => isset(EmployeeProfile::EMPLOYMENT_TYPES[$text('employment_type')]) ? $text('employment_type') : null,
            'status' => isset(self::STATUSES[$text('status')]) || isset(self::REPORT_LISTS[$text('status')]) ? $text('status') : 'active',
            'manager_id' => $number('manager_id'),
            'sort' => isset(self::SORTS[$text('sort')]) ? $text('sort') : 'name',
        ];
    }

    /**
     * One page of the people the filters match.
     *
     * @param  array<string, mixed>  $filters  From filters().
     * @return LengthAwarePaginator<int, User>
     */
    public function page(User $actor, array $filters): LengthAwarePaginator
    {
        return $this->query($actor, $filters)->paginate(self::PER_PAGE)->withQueryString();
    }

    /**
     * Every person the filters match, read a chunk at a time, for the CSV file.
     *
     * @param  array<string, mixed>  $filters  From filters().
     * @return iterable<int, User>
     */
    public function each(User $actor, array $filters): iterable
    {
        return $this->query($actor, $filters)->lazy(500);
    }

    /**
     * The people the filters match, with what each row shows loaded alongside: never a query per row.
     *
     * @param  array<string, mixed>  $filters  From filters().
     * @return Builder<User>
     */
    public function query(User $actor, array $filters): Builder
    {
        $query = User::query()
            ->select('users.*')
            ->leftJoin('employee_profiles as ep', 'ep.user_id', '=', 'users.id')
            ->where(fn (Builder $people) => $people->whereNull('users.role')->orWhere('users.role', '!=', Role::MachineService->value))
            ->with([
                'employeeProfile.company:id,name,country,kind,parent_id',
                'employeeProfile.grade:id,code,name',
                'department:id,name',
                'reportsTo:id,name',
                'staffProfile:id,user_id,joined_on',
            ]);

        $this->scopeFor($actor)->constrainUsers($query, 'users.id');

        $today = LeaveDesk::today();

        match ($filters['status']) {
            'joined_month' => $query->whereBetween('ep.joined_on', [$today->startOfMonth()->toDateString(), $today->toDateString()]),
            'joined_year' => $query->whereBetween('ep.joined_on', [$today->startOfYear()->toDateString(), $today->toDateString()]),
            'left_month' => $query->whereBetween('ep.left_on', [$today->startOfMonth()->toDateString(), $today->toDateString()]),
            'left_year' => $query->whereBetween('ep.left_on', [$today->startOfYear()->toDateString(), $today->toDateString()]),
            'documents_expiring' => $query->where('users.is_active', true)->whereIn('users.id', fn ($documents) => $documents
                ->select('user_id')->from('employee_documents')
                ->whereBetween('expires_on', [$today->toDateString(), $today->addDays(60)->toDateString()])),
            'left' => $query->where('users.is_active', false),
            'all' => $query,
            'probation' => $query->where('users.is_active', true)->whereNotNull('ep.probation_ends_on')
                ->where(fn (Builder $open) => $open->whereNull('ep.probation_outcome')->orWhere('ep.probation_outcome', 'extended')),
            'leaving' => $query->where('users.is_active', true)
                ->where(fn (Builder $leaving) => $leaving->whereNotNull('ep.exit_type')->orWhereNotNull('ep.resigned_on')->orWhereNotNull('ep.left_on')),
            default => $query->where('users.is_active', true),
        };

        if ($filters['q'] !== '') {
            $like = '%'.addcslashes($filters['q'], '%_\\').'%';
            $query->where(fn (Builder $found) => $found->where('users.name', 'like', $like)
                ->orWhere('users.email', 'like', $like)
                ->orWhere('ep.employee_no', 'like', $like));
        }

        if ($filters['company_id'] !== null) {
            $query->whereIn('ep.company_id', $this->withBranches($actor, $filters['company_id']));
        }

        if ($filters['country'] !== null) {
            $query->whereIn('ep.company_id', $this->companies($actor)->where('country', $filters['country'])->pluck('id')->all());
        }

        $query->when($filters['department_id'], fn (Builder $q, int $id) => $q->where('users.department_id', $id))
            ->when($filters['grade_id'], fn (Builder $q, int $id) => $q->where('ep.grade_id', $id))
            ->when($filters['manager_id'], fn (Builder $q, int $id) => $q->where('users.reports_to_id', $id))
            ->when($filters['employment_type'], fn (Builder $q, string $type) => $type === 'employee'
                ? $q->where(fn (Builder $kind) => $kind->where('ep.employment_type', 'employee')->orWhereNull('ep.employment_type'))
                : $q->where('ep.employment_type', $type));

        if ($filters['sort'] === 'joined') {
            $query->orderByRaw('ep.joined_on is null')->orderByDesc('ep.joined_on');
        }

        return $query->orderBy('users.name')->orderBy('users.id');
    }

    /**
     * People for the person picker: up to PICKER_LIMIT active staff whose name (or, within the caller's HR reach, email
     * or employee number) matches. "all" offers any colleague and returns names only.
     *
     * @return list<array{id: int, name: string, employee_no?: string|null, company?: string|null}>
     */
    public function search(User $actor, string $text, string $scope = 'managed'): array
    {
        $text = Str::limit(trim($text), 100, '');

        if ($text === '') {
            return [];
        }

        $like = '%'.addcslashes($text, '%_\\').'%';
        $query = User::query()->where('users.is_active', true)
            ->where(fn (Builder $people) => $people->whereNull('users.role')->orWhere('users.role', '!=', Role::MachineService->value))
            ->orderBy('users.name')->limit(self::PICKER_LIMIT);

        if ($scope === 'all') {
            return $query->where('users.name', 'like', $like)->get(['users.id', 'users.name'])
                ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])->all();
        }

        $reach = $scope === 'visible' ? $this->scopes->visible($actor) : $this->scopes->managed($actor);
        $reach->constrainUsers($query, 'users.id');

        return $query
            ->leftJoin('employee_profiles as ep', 'ep.user_id', '=', 'users.id')
            ->leftJoin('hr_companies as hc', 'hc.id', '=', 'ep.company_id')
            ->where(fn (Builder $found) => $found->where('users.name', 'like', $like)
                ->orWhere('users.email', 'like', $like)
                ->orWhere('ep.employee_no', 'like', $like))
            ->get(['users.id', 'users.name', 'ep.employee_no', 'hc.name as company_name'])
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'employee_no' => $user->getAttribute('employee_no'),
                'company' => $user->getAttribute('company_name'),
            ])->all();
    }

    /** What the person's status reads as in the list: left, leaving, on probation or on staff. */
    public static function statusOf(User $person): string
    {
        $file = $person->employeeProfile;

        return match (true) {
            ! $person->is_active => 'Left',
            $file !== null && ($file->exit_type !== null || $file->resigned_on !== null || $file->left_on !== null) => 'Leaving',
            $file?->probationOpen() === true => 'On probation',
            default => 'On staff',
        };
    }

    /** The day the person joined: from their employee file, else from their staff profile. */
    public static function joinedOn(User $person): ?CarbonImmutable
    {
        return $person->employeeProfile?->joined_on
            ?? ($person->staffProfile?->joined_on ? CarbonImmutable::parse($person->staffProfile->joined_on) : null);
    }

    /**
     * The CSV file's heading and one line per person. No pay, bank or private contact details.
     *
     * @return list<string>
     */
    public static function csvHeading(): array
    {
        return ['Name', 'Employee no.', 'Email', 'Designation', 'Company', 'Country', 'Department', 'Grade', 'Employment type', 'Manager', 'Joined', 'Status'];
    }

    /** @return list<string> */
    public static function csvLine(User $person): array
    {
        $file = $person->employeeProfile;

        return [
            $person->name,
            (string) $file?->employee_no,
            (string) $person->email,
            (string) $file?->designation,
            (string) $file?->company?->name,
            (string) $file?->company?->country,
            (string) $person->department?->name,
            $file?->grade ? $file->grade->code.' · '.$file->grade->name : '',
            EmployeeProfile::EMPLOYMENT_TYPES[$file?->employment_type ?? 'employee'] ?? (string) $file?->employment_type,
            (string) $person->reportsTo?->name,
            (string) self::joinedOn($person)?->toDateString(),
            self::statusOf($person),
        ];
    }

    /**
     * A company with every branch under it that the person may filter by.
     *
     * @return list<int>
     */
    private function withBranches(User $actor, int $companyId): array
    {
        $companies = $this->companies($actor);
        $ids = [];
        $queue = [$companyId];

        while ($queue !== []) {
            $id = array_shift($queue);

            if (in_array($id, $ids, true)) {
                continue;
            }

            $ids[] = $id;
            array_push($queue, ...$companies->where('parent_id', $id)->pluck('id')->all());
        }

        return $ids;
    }
}
