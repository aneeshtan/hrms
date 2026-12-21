<?php

namespace App\Http\Controllers\Hr;

use App\Auth\Role;
use App\Hr\Access\AccessGrants;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Org\Organisation;
use App\Http\Controllers\Controller;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrCostCentre;
use App\Models\HrGrade;
use App\Models\User;
use App\Team\Departments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The Organisation page: the companies and branches, grades and cost centres HR looks after, and for HR over the whole
 * group, who looks after which part of it. All of it needs Manage HR; each HR person sees and changes their own part.
 */
class OrganisationController extends Controller
{
    public function __construct(
        private readonly Organisation $organisation,
        private readonly HrAccess $access,
        private readonly AccessGrants $grants,
    ) {}

    public function index(Request $request): View
    {
        Gate::authorize(HrAccess::PERMISSION);
        $actor = $request->user();
        $scope = $this->access->managed($actor);
        $groupHr = $scope->isAll();
        $companies = $this->organisation->companiesFor($actor);
        $costCentres = $this->organisation->costCentresFor($actor);
        $activeProfiles = EmployeeProfile::query()
            ->join('users', 'users.id', '=', 'employee_profiles.user_id')
            ->where('users.is_active', true);

        return view('hr.organisation.index', [
            'groupHr' => $groupHr,
            'companies' => $companies->values(),
            'tree' => $this->tree($companies),
            'editingCompany' => $companies->get($request->integer('company')),
            'grades' => $this->organisation->grades()->values(),
            'costCentres' => $costCentres,
            'editingCostCentre' => $costCentres->firstWhere('id', $request->integer('cost_centre')),
            'peopleByCompany' => $scope->constrainByCompany((clone $activeProfiles)->whereNotNull('employee_profiles.company_id'), 'employee_profiles.company_id')
                ->selectRaw('employee_profiles.company_id as company_id, count(*) as people')
                ->groupBy('employee_profiles.company_id')
                ->pluck('people', 'company_id'),
            'peopleByGrade' => $scope->constrainByCompany(EmployeeProfile::query()->whereNotNull('grade_id'), 'company_id')
                ->selectRaw('grade_id, count(*) as people')
                ->groupBy('grade_id')
                ->pluck('people', 'grade_id'),
            ...($groupHr ? $this->accessData() : []),
        ]);
    }

    /** Gives someone HR work or a read-only view over part of the group. Group HR only. */
    public function storeAccess(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($request->user());

        $input = $request->validate([
            'user_id' => ['required', 'integer'],
            'capability' => ['required', Rule::in(array_keys(HrAccessGrant::CAPABILITIES))],
            'level' => ['required', Rule::in(array_keys(HrAccessGrant::LEVELS))],
            'country' => ['nullable', 'required_if:level,'.HrAccessGrant::COUNTRY, 'string', 'alpha', 'size:2'],
            'company_id' => ['nullable', 'required_if:level,'.HrAccessGrant::COMPANY, 'integer'],
            'sees_pay' => ['nullable', 'boolean'],
        ], [
            'country.required_if' => 'Choose the country.',
            'company_id.required_if' => 'Choose the company or branch.',
        ]);
        $holder = User::query()->find($input['user_id']);

        if ($holder === null) {
            return $this->back('hr-access')->with('hr_error', 'Choose the person.')->withInput();
        }

        try {
            $grant = $this->grants->grant($holder, $input, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back('hr-access')->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->back('hr-access')->with('hr_status', $holder->name.' now has '.($grant->capability === HrAccessGrant::HR ? 'HR work' : 'a read-only view').' over: '.$this->grants->describe($grant).'.');
    }

    /** Takes an entry away. Group HR only. */
    public function destroyAccess(Request $request, HrAccessGrant $hrAccessGrant): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($request->user());
        $name = $hrAccessGrant->user?->name ?? 'The person';
        $where = $this->grants->describe($hrAccessGrant);

        try {
            $this->grants->revoke($hrAccessGrant, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back('hr-access')->with('hr_error', $denied->getMessage());
        }

        return $this->back('hr-access')->with('hr_status', $name.'\'s entry for '.$where.' is removed.');
    }

    public function storeCompany(Request $request): RedirectResponse
    {
        return $this->saveCompany($request, null);
    }

    public function updateCompany(Request $request, HrCompany $hrCompany): RedirectResponse
    {
        return $this->saveCompany($request, $hrCompany);
    }

    public function storeGrade(Request $request): RedirectResponse
    {
        return $this->saveGrade($request, null);
    }

    public function updateGrade(Request $request, HrGrade $hrGrade): RedirectResponse
    {
        return $this->saveGrade($request, $hrGrade);
    }

    /** Creates grades A to K, only while there are no grades. */
    public function standardGrades(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        return $this->organisation->addStandardGrades($request->user()) === 0
            ? $this->back('grades')->with('hr_error', 'There are grades already, so the standard ones were not added.')
            : $this->back('grades')->with('hr_status', 'Grades A to K are added. Change their names, leave and notice to suit.');
    }

    public function storeCostCentre(Request $request): RedirectResponse
    {
        return $this->saveCostCentre($request, null);
    }

    public function updateCostCentre(Request $request, HrCostCentre $hrCostCentre): RedirectResponse
    {
        return $this->saveCostCentre($request, $hrCostCentre);
    }

    private function saveCompany(Request $request, ?HrCompany $company): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'kind' => ['required', Rule::in(array_keys(HrCompany::KINDS))],
            'parent_id' => ['nullable', 'integer', Rule::exists('hr_companies', 'id')],
            'country' => ['required', 'string', 'alpha', 'size:2'],
            'city' => ['nullable', 'string', 'max:80'],
            'currency' => ['required', 'string', 'alpha', 'size:3'],
            'work_pattern' => ['required', Rule::in(array_keys(HrCompany::WORK_PATTERNS))],
            'leave_counting' => ['required', Rule::in(array_keys(HrCompany::LEAVE_COUNTING))],
            'timezone' => ['nullable', 'timezone:all'],
            'employee_no_prefix' => ['nullable', 'string', 'alpha_dash', 'max:10'],
            'status' => ['required', Rule::in(array_keys(HrCompany::STATUSES))],
            'is_active' => ['nullable', 'boolean'],
        ], [
            'country.size' => 'Give the country as its two-letter code, e.g. AE, IN, DE.',
            'currency.size' => 'Give the currency as its three-letter code, e.g. USD, AED, EUR.',
        ]);
        $input['parent_id'] ??= null;
        $input['is_active'] = (bool) ($input['is_active'] ?? ($company === null ? true : $company->is_active));

        try {
            $saved = $this->organisation->saveCompany($company, $input, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back('companies')->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->back('companies')->with('hr_status', $saved->name.' is '.($company === null ? 'added' : 'saved').'.');
    }

    private function saveGrade(Request $request, ?HrGrade $grade): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);

        $input = $request->validate([
            'code' => ['required', 'string', 'alpha_dash', 'max:10', Rule::unique('hr_grades', 'code')->ignore($grade?->id)],
            'name' => ['required', 'string', 'max:80'],
            'position_class_from' => ['nullable', 'integer', 'min:0', 'max:999'],
            'position_class_to' => ['nullable', 'integer', 'min:0', 'max:999', 'gte:position_class_from'],
            'band' => ['nullable', 'string', 'max:40'],
            'career_level' => ['nullable', 'string', 'max:60'],
            'notice_months' => ['required', 'integer', 'min:0', 'max:12'],
            'annual_leave_days' => ['nullable', 'numeric', 'min:0', 'max:99'],
            'bonus_months' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['nullable', 'boolean'],
        ]);
        $input['sort_order'] = (int) ($input['sort_order'] ?? ($grade === null ? (int) HrGrade::query()->max('sort_order') + 1 : $grade->sort_order));
        $input['is_active'] = (bool) ($input['is_active'] ?? ($grade === null ? true : $grade->is_active));

        $saved = $this->organisation->saveGrade($grade, $input, $request->user());

        return $this->back('grades')->with('hr_status', 'Grade '.$saved->code.' is '.($grade === null ? 'added' : 'saved').'.');
    }

    private function saveCostCentre(Request $request, ?HrCostCentre $costCentre): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);

        $input = $request->validate([
            'company_id' => ['nullable', 'integer', Rule::exists('hr_companies', 'id')],
            'code' => ['required', 'string', 'alpha_dash', 'max:20'],
            'name' => ['required', 'string', 'max:120'],
            'gl_code' => ['nullable', 'string', 'max:30'],
            'is_active' => ['nullable', 'boolean'],
        ]);
        $input['company_id'] ??= null;
        $input['is_active'] = (bool) ($input['is_active'] ?? ($costCentre === null ? true : $costCentre->is_active));

        try {
            $saved = $this->organisation->saveCostCentre($costCentre, $input, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back('cost-centres')->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->back('cost-centres')->with('hr_status', 'Cost centre '.$saved->code.' is '.($costCentre === null ? 'added' : 'saved').'.');
    }

    /**
     * The companies as a tree: by country, each company followed by its branches, however deep. A branch whose company
     * is outside the list starts a line of its own.
     *
     * @param  Collection<int, HrCompany>  $companies  By id, in name order.
     * @return array<string, list<array{company: HrCompany, depth: int}>> By country code.
     */
    private function tree(Collection $companies): array
    {
        $children = $companies->groupBy(fn (HrCompany $company): int => $company->parent_id !== null && $companies->has($company->parent_id) ? $company->parent_id : 0);
        $seen = [];
        $rows = [];
        $walk = function (int $parentId, int $depth, string $country) use (&$walk, &$seen, &$rows, $children): void {
            foreach ($children->get($parentId, collect()) as $company) {
                if (isset($seen[$company->id])) {
                    continue;
                }

                $seen[$company->id] = true;
                $rows[$country][] = ['company' => $company, 'depth' => $depth];
                $walk($company->id, $depth + 1, $country);
            }
        };

        foreach ($children->get(0, collect())->sortBy(fn (HrCompany $company): string => $company->country.'|'.$company->name) as $root) {
            $seen[$root->id] = true;
            $rows[$root->country][] = ['company' => $root, 'depth' => 0];
            $walk($root->id, 1, $root->country);
        }

        foreach ($companies as $company) {
            if (! isset($seen[$company->id])) {
                $rows[$company->country][] = ['company' => $company, 'depth' => 0];
            }
        }

        ksort($rows);

        return $rows;
    }

    /** @return array<string, mixed> What the HR access section shows. */
    private function accessData(): array
    {
        $grants = HrAccessGrant::query()
            ->with(['user:id,name,role,is_active', 'company:id,name,kind,country'])
            ->get()
            ->sortBy(fn (HrAccessGrant $grant): string => mb_strtolower((string) $grant->user?->name).'|'.$grant->level.'|'.$grant->id)
            ->values();

        return [
            'accessGrants' => $grants,
            'grantWhere' => $grants->mapWithKeys(fn (HrAccessGrant $grant): array => [$grant->id => $this->grants->describe($grant)]),
            'grantCreators' => User::query()->whereIn('id', $grants->pluck('created_by')->filter()->unique())->pluck('name', 'id'),
            'wholeGroupHr' => $this->grants->wholeGroupWithoutEntries(),
            'grantStaff' => Departments::staff(User::query())->where('role', '!=', Role::Administrator->value)->orderBy('name')->get(['id', 'name']),
            'grantCountries' => HrCompany::query()->distinct()->orderBy('country')->pluck('country'),
        ];
    }

    private function back(string $anchor): RedirectResponse
    {
        return redirect()->to(route('hr.organisation.index').'#'.$anchor);
    }
}
