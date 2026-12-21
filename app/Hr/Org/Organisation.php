<?php

namespace App\Hr\Org;

use App\Audit\AuditLogger;
use App\Hr\Access\HrScopes;
use App\Hr\Access\PersonChoices;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrCostCentre;
use App\Models\HrGrade;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The organisation HR keeps: the group's companies and branches, grades and cost centres, and the place each person
 * holds in it. HR changes the companies, branches and cost centres it looks after and the places of the people it
 * looks after; grades and new top-level companies are for HR over the whole group. Every change is audited. What a
 * grade gives a person (notice period, annual leave) is read from here, so the rules of each country stay data HR
 * enters.
 */
final class Organisation
{
    /** What HR sets about a person's place in the organisation. */
    public const PLACE_FIELDS = ['company_id', 'grade_id', 'cost_centre_id', 'designation', 'employment_type', 'dotted_line_id', 'hr_partner_id'];

    public const COMPANY_FIELDS = ['name', 'kind', 'parent_id', 'country', 'city', 'currency', 'work_pattern', 'leave_counting', 'timezone', 'employee_no_prefix', 'status', 'is_active'];

    public const GRADE_FIELDS = ['code', 'name', 'position_class_from', 'position_class_to', 'band', 'career_level', 'notice_months', 'annual_leave_days', 'bonus_months', 'sort_order', 'is_active'];

    public const COST_CENTRE_FIELDS = ['company_id', 'code', 'name', 'gl_code', 'is_active'];

    /** The notice period, in months, of someone with no grade. */
    public const DEFAULT_NOTICE_MONTHS = 1;

    /** The standard grades, with the notice period in months each one carries. */
    private const STANDARD_GRADES = ['A' => 1, 'B' => 1, 'C' => 1, 'D' => 1, 'E' => 1, 'F' => 2, 'G' => 2, 'H' => 3, 'I' => 3, 'J' => 3, 'K' => 3];

    /** @var Collection<int, HrGrade>|null Every grade by id, remembered for looking up many people's grades in one go. */
    private ?Collection $grades = null;

    /** @var Collection<int, HrCompany>|null Every company and branch by id, remembered the same way. */
    private ?Collection $companies = null;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly PersonChoices $choices,
    ) {}

    /**
     * Every company and branch by id, in name order, read afresh.
     *
     * @return Collection<int, HrCompany>
     */
    public function companies(): Collection
    {
        return $this->companies = HrCompany::query()->orderBy('name')->get()->keyBy('id');
    }

    /**
     * Every grade by id, in the order HR gave them, read afresh.
     *
     * @return Collection<int, HrGrade>
     */
    public function grades(): Collection
    {
        return $this->grades = HrGrade::query()->orderBy('sort_order')->orderBy('code')->get()->keyBy('id');
    }

    /** Drops what this instance remembers, so the next lookup reads the grades and companies again. */
    public function forget(): void
    {
        $this->grades = null;
        $this->companies = null;
    }

    /** @return Collection<int, HrCostCentre> */
    public function costCentres(): Collection
    {
        return HrCostCentre::query()->orderBy('code')->get();
    }

    /**
     * The companies and branches this person looks after for HR, by id, in name order.
     *
     * @return Collection<int, HrCompany>
     */
    public function companiesFor(User $actor): Collection
    {
        return $this->access->managed($actor)->constrainByCompany(HrCompany::query(), 'id')->orderBy('name')->get()->keyBy('id');
    }

    /**
     * The cost centres of the companies this person looks after, with the whole-group ones when asked for (to pick
     * from on a person's file; only HR for the whole group changes those).
     *
     * @return Collection<int, HrCostCentre>
     */
    public function costCentresFor(User $actor, bool $withGroupWide = false): Collection
    {
        $scope = $this->access->managed($actor);

        if ($scope->isAll()) {
            return $this->costCentres();
        }

        return HrCostCentre::query()
            ->where(fn ($query) => $scope->constrainByCompany($query)->when($withGroupWide, fn ($inner) => $inner->orWhereNull('company_id')))
            ->orderBy('code')
            ->get();
    }

    /**
     * Adds a company or branch, or changes one.
     *
     * @param  array<string, mixed>  $input  Any of COMPANY_FIELDS.
     */
    public function saveCompany(?HrCompany $company, array $input, User $actor): HrCompany
    {
        $this->authorize($actor);

        if ($company !== null) {
            $this->access->authorizeCompany($actor, $company);
        }

        $company ??= new HrCompany;
        $input = $this->blanksToNull($input);

        foreach (['country', 'currency'] as $code) {
            if (isset($input[$code])) {
                $input[$code] = strtoupper((string) $input[$code]);
            }
        }

        $kind = $input['kind'] ?? $company->kind;
        $parentId = array_key_exists('parent_id', $input) ? $input['parent_id'] : $company->parent_id;

        if ($kind === 'branch' && $parentId === null) {
            throw new LeaveDenied('Choose the company this branch belongs to.');
        }

        if ($parentId !== null && $company->exists && (int) $parentId === $company->id) {
            throw new LeaveDenied('A company cannot belong to itself.');
        }

        if (! $company->exists || (int) $parentId !== (int) $company->parent_id) {
            $parentId === null ? $this->access->authorizeGroup($actor) : $this->access->authorizeCompany($actor, (int) $parentId);
        }

        try {
            $company = DB::transaction(function () use ($company, $input, $actor): HrCompany {
                $saved = $this->store($company, $input, self::COMPANY_FIELDS, $actor, 'hr_company');

                if (! $this->access->managesCompany($actor, $saved)) {
                    throw new LeaveDenied('That would put '.$saved->name.' outside the companies you look after. Ask HR for the whole group.');
                }

                return $saved;
            });
        } catch (LeaveDenied $denied) {
            app(HrScopes::class)->forget();

            throw $denied;
        }

        $this->companies = null;

        return $company;
    }

    /**
     * Adds a grade, or changes one.
     *
     * @param  array<string, mixed>  $input  Any of GRADE_FIELDS.
     */
    public function saveGrade(?HrGrade $grade, array $input, User $actor): HrGrade
    {
        $this->authorize($actor);
        $this->access->authorizeGroup($actor);
        $input = $this->blanksToNull($input);

        if (isset($input['code'])) {
            $input['code'] = strtoupper((string) $input['code']);
        }

        $grade = $this->store($grade ?? new HrGrade, $input, self::GRADE_FIELDS, $actor, 'hr_grade');
        $this->grades = null;

        return $grade;
    }

    /**
     * Adds a cost centre, or changes one.
     *
     * @param  array<string, mixed>  $input  Any of COST_CENTRE_FIELDS.
     */
    public function saveCostCentre(?HrCostCentre $costCentre, array $input, User $actor): HrCostCentre
    {
        $this->authorize($actor);

        if ($costCentre !== null) {
            $this->access->authorizeCompany($actor, $costCentre->company_id);
        }

        $costCentre ??= new HrCostCentre;
        $input = $this->blanksToNull($input);

        if (isset($input['code'])) {
            $input['code'] = strtoupper((string) $input['code']);
        }

        $code = $input['code'] ?? $costCentre->code;
        $companyId = array_key_exists('company_id', $input) ? $input['company_id'] : $costCentre->company_id;
        $this->access->authorizeCompany($actor, $companyId === null ? null : (int) $companyId);
        $taken = HrCostCentre::query()
            ->where('code', $code)
            ->when($companyId === null, fn ($query) => $query->whereNull('company_id'), fn ($query) => $query->where('company_id', $companyId))
            ->when($costCentre->exists, fn ($query) => $query->whereKeyNot($costCentre->id))
            ->exists();

        if ($taken) {
            throw new LeaveDenied('Cost centre '.$code.' already exists there. Use another code.');
        }

        return $this->store($costCentre, $input, self::COST_CENTRE_FIELDS, $actor, 'hr_cost_centre');
    }

    /**
     * Creates grades A to K when there are no grades yet: one month's notice for A to E, two for F and G, three for
     * H to K, and 25 days of annual leave (30 for J and K).
     *
     * @return int How many grades were added: 11, or 0 when grades already exist.
     */
    public function addStandardGrades(User $actor): int
    {
        $this->authorize($actor);
        $this->access->authorizeGroup($actor);

        if (HrGrade::query()->exists()) {
            return 0;
        }

        $order = 0;

        foreach (self::STANDARD_GRADES as $code => $noticeMonths) {
            HrGrade::query()->create([
                'code' => $code,
                'name' => 'Grade '.$code,
                'notice_months' => $noticeMonths,
                'annual_leave_days' => in_array($code, ['J', 'K'], true) ? 30 : 25,
                'sort_order' => ++$order,
            ]);
        }

        $this->grades = null;
        $this->audit->record('hr_standard_grades_added', $actor, 'hr_grade', null, null, ['codes' => array_keys(self::STANDARD_GRADES)]);

        return $order;
    }

    /**
     * Takes the next employee number of a company: its prefix and a four-digit counter, e.g. "AE0042". Two people
     * are never given the same number, and a number already on someone's file is skipped. A branch with no prefix of
     * its own draws from its company's run.
     */
    public function nextEmployeeNo(HrCompany $company): string
    {
        $sourceId = $company->employee_no_prefix === null && $company->parent_id !== null ? $company->parent_id : $company->id;

        return DB::transaction(function () use ($sourceId, $company): string {
            $source = HrCompany::query()->lockForUpdate()->findOrFail($sourceId);

            do {
                $number = ($source->employee_no_prefix ?? '').str_pad((string) $source->employee_no_next, 4, '0', STR_PAD_LEFT);
                $source->employee_no_next++;
            } while (EmployeeProfile::query()->where('employee_no', $number)->exists());

            $source->save();

            if ($source->id === $company->id) {
                $company->setRawAttributes($source->getAttributes(), true);
            }

            return $number;
        });
    }

    /**
     * Sets a person's place in the organisation. Someone placed in a company for the first time, with no employee
     * number yet, is given that company's next one. HR must look after the person and, when the company changes, the
     * company they are moved to, so country HR cannot move someone into another country.
     *
     * @param  array<string, mixed>  $input  Any of PLACE_FIELDS.
     * @param  bool  $approved  A change request whose decider is already checked, who may be a manager outside HR.
     */
    public function place(User $person, array $input, User $actor, bool $approved = false): EmployeeProfile
    {
        $input = $this->blanksToNull($input);
        $profile = EmployeeProfile::query()->firstOrNew(['user_id' => $person->id]);

        if (! $approved) {
            $this->authorize($actor);
            $newCompanyId = array_key_exists('company_id', $input) ? $this->idOrNull($input['company_id']) : $profile->company_id;

            // Someone in no company yet (a new joiner) belongs to nobody's country or company: the HR people of the
            // company they are joining place them. Anyone already placed is their own HR's to change.
            if ($profile->company_id === null && $newCompanyId !== null) {
                $this->access->authorizeCompany($actor, $newCompanyId);
            } else {
                $this->access->authorizePerson($actor, $person);

                if ($newCompanyId !== $profile->company_id) {
                    $this->access->authorizeCompany($actor, $newCompanyId);
                }
            }

            $costCentreId = array_key_exists('cost_centre_id', $input) ? $this->idOrNull($input['cost_centre_id']) : null;

            if ($costCentreId !== null && $costCentreId !== $profile->cost_centre_id) {
                $costCentreCompany = HrCostCentre::query()->whereKey($costCentreId)->value('company_id');
                $costCentreCompany === null || $this->access->authorizeCompany($actor, (int) $costCentreCompany);
            }
        }

        $before = $this->placeFacts($profile);

        foreach (self::PLACE_FIELDS as $field) {
            if (array_key_exists($field, $input)) {
                $profile->{$field} = $input[$field];
            }
        }

        $profile->employment_type ??= 'employee';
        $company = $profile->company_id === null ? null : HrCompany::query()->find($profile->company_id);

        if ($profile->isDirty('company_id') && $company !== null && (! $company->isConfirmed() || ! $company->is_active)) {
            throw new LeaveDenied($company->name.' is '.($company->is_active ? 'still a draft. Confirm it' : 'not active. Make it active').' on Organisation before placing people in it.');
        }

        foreach (['dotted_line_id', 'hr_partner_id'] as $field) {
            if ($profile->{$field} !== null && (int) $profile->{$field} === $person->id) {
                throw new LeaveDenied('Choose someone other than '.$person->name.' themselves.');
            }
        }

        if (! $approved) {
            $this->assertPeopleNamed($profile, $person, $actor);
        }

        DB::transaction(function () use ($profile, $company): void {
            if ($company !== null && $profile->employee_no === null) {
                $profile->employee_no = $this->nextEmployeeNo($company);
            }

            $profile->save();
        });

        $this->audit->record('employee_organisation_saved', $actor, 'user', $person->id, $before, $this->placeFacts($profile));

        return $profile;
    }

    public function gradeOf(User $person): ?HrGrade
    {
        $gradeId = $person->employeeProfile?->grade_id;

        return $gradeId === null ? null : ($this->grades ?? $this->grades())->get($gradeId);
    }

    public function companyOf(User $person): ?HrCompany
    {
        $companyId = $person->employeeProfile?->company_id;

        return $companyId === null ? null : ($this->companies ?? $this->companies())->get($companyId);
    }

    /** The notice a person gives or is given, in months: their grade's, or one month with no grade. */
    public function noticeMonths(User $person): int
    {
        return $this->gradeOf($person)?->notice_months ?? self::DEFAULT_NOTICE_MONTHS;
    }

    /** The annual leave a person's grade gives, when they have a grade and it sets a figure. */
    public function annualLeaveDays(User $person): ?float
    {
        return $this->gradeOf($person)?->annual_leave_days;
    }

    private function idOrNull(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    private function authorize(User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
    }

    /**
     * @template TModel of Model
     *
     * @param  TModel  $record
     * @param  array<string, mixed>  $input
     * @param  list<string>  $fields
     * @return TModel
     */
    private function store(Model $record, array $input, array $fields, User $actor, string $entity): Model
    {
        $created = ! $record->exists;
        $before = $created ? null : $record->only($fields);

        foreach ($fields as $field) {
            if (array_key_exists($field, $input)) {
                $record->{$field} = $input[$field];
            }
        }

        $record->save();
        $this->audit->record($entity.($created ? '_added' : '_changed'), $actor, $entity, $record->id, $before, $record->only($fields));

        return $record;
    }

    /**
     * A dotted line manager is any active colleague; an HR partner is someone doing HR for the person's company,
     * unless HR for the whole group names them. A value left as it was is never questioned.
     */
    private function assertPeopleNamed(EmployeeProfile $profile, User $person, User $actor): void
    {
        if ($profile->isDirty('dotted_line_id') && $profile->dotted_line_id !== null && ! $this->choices->isColleague((int) $profile->dotted_line_id, $person->id)) {
            throw new LeaveDenied('Choose an active colleague as the dotted line manager.');
        }

        if ($profile->isDirty('hr_partner_id') && $profile->hr_partner_id !== null
            && ! $this->choices->mayBeHrPartner($actor, $person, (int) $profile->hr_partner_id, $profile->company_id === null ? null : (int) $profile->company_id)) {
            throw new LeaveDenied('Choose an HR partner who does HR for '.$person->name.'\'s company.');
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function blanksToNull(array $input): array
    {
        return array_map(fn (mixed $value): mixed => $value === '' ? null : $value, $input);
    }

    /** @return array<string, mixed> */
    private function placeFacts(EmployeeProfile $profile): array
    {
        return $profile->only([...self::PLACE_FIELDS, 'employee_no']);
    }
}
