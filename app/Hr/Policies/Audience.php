<?php

namespace App\Hr\Policies;

use App\Hr\Access\HrScopes;
use App\Models\HrPolicy;
use App\Models\User;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Who a policy is for. A policy with no limit is for everyone; otherwise a person must match every limit set:
 * department, country, company and grades (one of those listed, or none of those left out). Company and grade are read from the employee file and the country from the
 * person's company, when those columns exist: they belong to another module, so a limit that cannot be read matches
 * nobody. What the database holds is checked once per request.
 *
 * The same limits decide which HR people look after a policy, course or survey: one with no company and no country is
 * for the whole group, so group HR keeps it; one for a company is kept by HR covering that company; one for a country
 * by HR covering every company in that country.
 */
#[Scoped]
final class Audience
{
    public const GRADE_MESSAGES = ['grade_ids.required_if' => 'Tick at least one grade, or choose "Every grade".'];

    /** @var array<string, bool> */
    private array $has = [];

    /** @var array<int, list<string>> The countries each person looks after whole, by person. */
    private array $countries = [];

    /**
     * The countries every company and branch of which the person does HR for: every country for group HR.
     *
     * @return list<string>
     */
    public function countriesManaged(User $actor): array
    {
        if (isset($this->countries[$actor->id])) {
            return $this->countries[$actor->id];
        }

        $scope = app(HrScopes::class)->managed($actor);
        $byCountry = DB::table('hr_companies')->get(['id', 'country'])->groupBy(fn (object $company): string => strtoupper((string) $company->country));

        return $this->countries[$actor->id] = $byCountry
            ->filter(fn (Collection $companies): bool => $companies->every(fn (object $company): bool => $scope->coversCompany((int) $company->id)))
            ->keys()->map(fn ($country): string => (string) $country)->values()->all();
    }

    /**
     * Whether the person looks after a record limited to this country and company: group HR always; otherwise the
     * company must be theirs, or with no company the whole country. A record with neither is the whole group's.
     */
    public function managesAudience(User $actor, ?string $country, int|string|null $companyId): bool
    {
        $scope = app(HrScopes::class)->managed($actor);

        if ($scope->isAll()) {
            return true;
        }

        if ($companyId !== null && $companyId !== '') {
            return $scope->coversCompany((int) $companyId);
        }

        return $country !== null && $country !== '' && in_array(strtoupper($country), $this->countriesManaged($actor), true);
    }

    /** Whether the person looks after this policy, course or survey. */
    public function manages(User $actor, Model $record): bool
    {
        return $this->managesAudience($actor, $record->getAttribute('country_code'), $record->getAttribute('company_id'));
    }

    /**
     * The audience choices offered on a policy, course or survey form: for HR of part of the group, only their
     * companies and the countries they look after whole. Grades are the group's.
     *
     * @return array{companies: array<int, string>, grades: array<int, string>, countries: list<string>}
     */
    public function choicesFor(User $actor): array
    {
        $choices = $this->choices();
        $scope = app(HrScopes::class)->managed($actor);

        if ($scope->isAll()) {
            return $choices;
        }

        return [
            'companies' => array_filter($choices['companies'], fn (int|string $id): bool => $scope->coversCompany((int) $id), ARRAY_FILTER_USE_KEY),
            'grades' => $choices['grades'],
            'countries' => array_values(array_intersect($choices['countries'], $this->countriesManaged($actor))),
        ];
    }

    /**
     * Narrows a query of policies, courses or surveys to those the person looks after.
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $records
     * @return TBuilder
     */
    public function constrainManaged(Builder $records, User $actor, string $table = ''): Builder
    {
        $scope = app(HrScopes::class)->managed($actor);
        $prefix = $table === '' ? '' : $table.'.';

        if ($scope->isAll()) {
            return $records;
        }

        $countries = $this->countriesManaged($actor);

        return $records->where(fn ($mine) => $mine
            ->when($scope->companyIds !== [], fn ($either) => $either->whereIn($prefix.'company_id', $scope->companyIds), fn ($either) => $either->whereRaw('1 = 0'))
            ->when($countries !== [], fn ($either) => $either->orWhere(fn ($country) => $country->whereNull($prefix.'company_id')->whereIn($prefix.'country_code', $countries))));
    }

    /**
     * Narrows a query of users to the audience of a policy, course or survey, in the database: department, company,
     * country of the company and grades. Use it with Departments::staff() for "everyone on staff it is for".
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $users
     * @return TBuilder
     */
    public function constrainToAudience(Builder $users, Model $record, string $idColumn = 'users.id', string $departmentColumn = 'users.department_id'): Builder
    {
        $department = $record->getAttribute('department_id');
        $company = $record->getAttribute('company_id');
        $country = $record->getAttribute('country_code');
        $grades = $record->getAttribute('grade_ids');
        $excluded = (bool) $record->getAttribute('grades_excluded');
        $files = fn (callable $where) => fn ($profiles) => $where($profiles->select('user_id')->from('employee_profiles'));

        if ($department !== null) {
            $users->where($departmentColumn, (int) $department);
        }

        if ($company !== null) {
            $users->whereIn($idColumn, $files(fn ($profiles) => $profiles->where('company_id', (int) $company)));
        }

        if ($country !== null && $country !== '') {
            $users->whereIn($idColumn, $files(fn ($profiles) => $profiles->whereIn('company_id', fn ($companies) => $companies
                ->select('id')->from('hr_companies')->where('country', strtoupper((string) $country)))));
        }

        if (is_array($grades) && $grades !== []) {
            $ids = array_map(intval(...), $grades);
            $excluded
                ? $users->whereNotIn($idColumn, $files(fn ($profiles) => $profiles->whereIn('grade_id', $ids)))
                : $users->whereIn($idColumn, $files(fn ($profiles) => $profiles->whereIn('grade_id', $ids)));
        }

        return $users;
    }

    public function knowsCompanies(): bool
    {
        return $this->has['companies'] ??= Schema::hasTable('hr_companies') && Schema::hasColumn('employee_profiles', 'company_id');
    }

    public function knowsCountries(): bool
    {
        return $this->has['countries'] ??= $this->knowsCompanies() && Schema::hasColumn('hr_companies', 'country');
    }

    public function knowsGrades(): bool
    {
        return $this->has['grades'] ??= Schema::hasTable('hr_grades') && Schema::hasColumn('employee_profiles', 'grade_id');
    }

    /**
     * What decides the audience, for each of these people.
     *
     * @param  Collection<int, User>  $people
     * @return array<int, array{department: int|null, company: int|null, grade: int|null, country: string|null}>
     */
    public function facts(Collection $people): array
    {
        $files = [];
        $countries = [];

        if ($people->isNotEmpty() && ($this->knowsCompanies() || $this->knowsGrades())) {
            $columns = ['user_id', ...($this->knowsCompanies() ? ['company_id'] : []), ...($this->knowsGrades() ? ['grade_id'] : [])];
            $files = DB::table('employee_profiles')->whereIn('user_id', $people->pluck('id')->all())->get($columns)->keyBy('user_id')->all();
        }

        if ($files !== [] && $this->knowsCountries()) {
            $countries = DB::table('hr_companies')->pluck('country', 'id')->all();
        }

        $facts = [];

        foreach ($people as $person) {
            $file = $files[$person->id] ?? null;
            $company = isset($file->company_id) ? (int) $file->company_id : null;
            $country = $company === null ? '' : strtoupper(trim((string) ($countries[$company] ?? '')));

            $facts[$person->id] = [
                'department' => $person->department_id,
                'company' => $company,
                'grade' => isset($file->grade_id) ? (int) $file->grade_id : null,
                'country' => $country === '' ? null : $country,
            ];
        }

        return $facts;
    }

    /** @param  array{department: int|null, company: int|null, grade: int|null, country: string|null}  $facts */
    public function includes(HrPolicy $policy, array $facts): bool
    {
        return ($policy->department_id === null || $policy->department_id === $facts['department'])
            && ($policy->company_id === null || $policy->company_id === $facts['company'])
            && $policy->coversGrade($facts['grade'])
            && ($policy->country_code === null || strtoupper($policy->country_code) === $facts['country']);
    }

    /**
     * How the grade choice of a policy or course form is checked.
     *
     * @param  array{companies: array<int, string>, grades: array<int, string>, countries: list<string>}  $choices
     * @return array<string, list<mixed>>
     */
    public static function gradeRules(array $choices): array
    {
        return [
            'grade_mode' => ['nullable', Rule::in(['all', 'only', 'except'])],
            'grade_ids' => ['nullable', 'array', 'required_if:grade_mode,only,except'],
            'grade_ids.*' => ['integer', Rule::in(array_keys($choices['grades']))],
        ];
    }

    /**
     * The grade choice of a form as a policy or course keeps it.
     *
     * @param  array<string, mixed>  $input  Validated with gradeRules().
     * @return array{grade_ids: list<int>|null, grades_excluded: bool}
     */
    public static function gradeLimit(array $input): array
    {
        $mode = $input['grade_mode'] ?? 'all';
        $grades = in_array($mode, ['only', 'except'], true) ? array_values(array_unique(array_map(intval(...), $input['grade_ids'] ?? []))) : [];

        return ['grade_ids' => $grades === [] ? null : $grades, 'grades_excluded' => $grades !== [] && $mode === 'except'];
    }

    /**
     * The choices HR has when limiting a policy. A list is empty when the database cannot tell who would match.
     *
     * @return array{companies: array<int, string>, grades: array<int, string>, countries: list<string>}
     */
    public function choices(): array
    {
        $named = fn (string $table): array => Schema::hasColumn($table, 'name')
            ? DB::table($table)->orderBy('name')->pluck('name', 'id')->all()
            : DB::table($table)->orderBy('id')->pluck('id', 'id')->map(fn ($id): string => '#'.$id)->all();

        return [
            'companies' => $this->knowsCompanies() ? $named('hr_companies') : [],
            'grades' => $this->knowsGrades() ? $named('hr_grades') : [],
            'countries' => $this->knowsCountries()
                ? DB::table('hr_companies')->whereNotNull('country')->distinct()->pluck('country')
                    ->map(fn ($country): string => strtoupper(trim((string) $country)))->filter()->unique()->sort()->values()->all()
                : [],
        ];
    }
}
