<?php

namespace App\Http\Controllers\Hr;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Org\Organisation;
use App\Hr\Org\Pay;
use App\Hr\Org\StaffFile;
use App\Hr\OwnRecord;
use App\Hr\Payroll\BankFiles;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\EmployeeDependant;
use App\Models\EmployeeProfile;
use App\Models\User;
use App\Team\Departments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * One person's full staff file. HR for the person sees and keeps all of it; pay, bank and personal details only where
 * their access opens pay. A country or general manager reads the file of the people their grant covers. The person
 * sees their own file and keeps only their dependants. Their reporting manager sees where they sit in the organisation
 * and nothing else. Opening someone else's pay and bank details is noted in the audit log.
 */
class StaffFileController extends Controller
{
    /** What a pay change is checked against, recorded by HR or asked for by someone in HR about themselves. */
    public const PAY_RULES = [
        'effective_on' => ['required', 'date', 'after:-10 years', 'before:+2 years'],
        'currency' => ['required', 'string', 'alpha', 'size:3'],
        'basic' => ['required', 'numeric', 'min:0', 'max:99999999'],
        'housing' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        'transport' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        'other' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        'reason' => ['required', 'string', 'max:200'],
    ];

    public function __construct(
        private readonly HrAccess $access,
        private readonly Organisation $organisation,
        private readonly Pay $pay,
        private readonly StaffFile $files,
        private readonly OwnRecord $ownRecord,
    ) {}

    public function show(Request $request, User $member): View
    {
        $viewer = $request->user();
        abort_if($member->role?->isMachine(), 404);
        abort_unless($this->access->canRead($viewer, $member), 403);

        $this->organisation->forget();
        $manages = $this->access->managesPerson($viewer, $member);
        $seesAll = $this->pay->canSee($viewer, $member);
        $keeps = $manages && $this->ownRecord->mayKeep($viewer, $member);
        $member->load([
            'reportsTo:id,name', 'department:id,name',
            'employeeProfile.company', 'employeeProfile.grade', 'employeeProfile.costCentre',
            'employeeProfile.dottedLine:id,name', 'employeeProfile.hrPartner:id,name',
        ]);

        if ($seesAll) {
            $this->pay->noteViewed($viewer, $member);
        }

        return view('hr.organisation.file', [
            'person' => $member,
            'file' => $member->employeeProfile,
            'own' => $viewer->id === $member->id,
            'manages' => $manages,
            'keeps' => $keeps,
            'seesAll' => $seesAll,
            'noticeMonths' => $this->organisation->noticeMonths($member),
            'currentPay' => $seesAll ? $this->pay->current($member) : null,
            'payHistory' => $manages && $seesAll ? $this->pay->history($member) : collect(),
            'dependants' => $seesAll ? $member->employeeDependants()->get() : collect(),
            'keepsDependants' => $this->files->canKeepDependants($viewer, $member),
            'companies' => $keeps ? $this->organisation->companiesFor($viewer)->values() : collect(),
            'grades' => $keeps ? $this->organisation->grades()->values() : collect(),
            'costCentres' => $keeps ? $this->organisation->costCentresFor($viewer, withGroupWide: true) : collect(),
            'staff' => $keeps ? $this->pickableStaff($viewer, $member) : collect(),
            'managers' => $keeps ? $this->pickableStaff($viewer, $member, $member->reports_to_id) : collect(),
            'departments' => $keeps ? Department::query()->active()->ordered()->get(['id', 'name']) : collect(),
            'documents' => $manages ? $member->employeeDocuments()->orderBy('expires_on')->get() : collect(),
            'buddyName' => $member->employeeProfile?->buddy_id ? User::query()->whereKey($member->employeeProfile->buddy_id)->value('name') : null,
            'hrPartners' => $keeps ? $this->access->hrPeople(withAdministrators: true, about: $member)->reject(fn (User $user): bool => $user->id === $member->id)->values() : collect(),
            'today' => LeaveDesk::today(),
        ]);
    }

    public function saveOrganisation(Request $request, User $member): RedirectResponse
    {
        $this->authorizeHr($member);

        if ($refused = $this->ownRefused($request, $member)) {
            return $refused;
        }

        $input = $request->validate([
            'company_id' => ['nullable', 'integer', Rule::exists('hr_companies', 'id')],
            'grade_id' => ['nullable', 'integer', Rule::exists('hr_grades', 'id')],
            'cost_centre_id' => ['nullable', 'integer', Rule::exists('hr_cost_centres', 'id')],
            'designation' => ['nullable', 'string', 'max:120'],
            'employment_type' => ['required', Rule::in(array_keys(EmployeeProfile::EMPLOYMENT_TYPES))],
            'dotted_line_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'hr_partner_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'department_id' => ['sometimes', 'nullable', 'integer', Rule::exists('departments', 'id')->whereNull('archived_at')],
            'reports_to_id' => ['sometimes', 'nullable', 'integer', Rule::in($this->pickableStaff($request->user(), $member, $member->reports_to_id)->pluck('id')->all())],
        ], ['reports_to_id.in' => 'Choose someone from the list. A person cannot report to themselves.']);

        if (($input['reports_to_id'] ?? null) !== null && $this->reportsUpTo((int) $input['reports_to_id'], $member->id)) {
            return $this->back($member, 'organisation')->with('hr_error', 'That would make a loop: the person chosen already reports, directly or further up, to '.$member->name.'.')->withInput();
        }

        foreach (['company_id', 'grade_id', 'cost_centre_id', 'designation', 'dotted_line_id', 'hr_partner_id'] as $field) {
            $input[$field] ??= null;
        }

        $numberBefore = EmployeeProfile::query()->where('user_id', $member->id)->value('employee_no');

        try {
            $profile = $this->organisation->place($member, array_diff_key($input, array_flip(['department_id', 'reports_to_id'])), $request->user());
            $this->saveLine($member, $input, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back($member, 'organisation')->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->back($member, 'organisation')->with('hr_status', $member->name.'\'s place in the organisation is saved.'
            .($numberBefore === null && $profile->employee_no !== null ? ' Their employee number is '.$profile->employee_no.'.' : ''));
    }

    public function savePersonal(Request $request, User $member): RedirectResponse
    {
        $this->authorizeHr($member);

        if ($refused = $this->ownRefused($request, $member)) {
            return $refused;
        }

        $input = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'title' => ['nullable', Rule::in(array_keys(EmployeeProfile::TITLES))],
            'gender' => ['nullable', Rule::in(array_keys(EmployeeProfile::GENDERS))],
            'marital_status' => ['nullable', Rule::in(array_keys(EmployeeProfile::MARITAL_STATUSES))],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'nationality' => ['nullable', Rule::in(EmployeeProfile::nationalitiesFor($member->employeeProfile?->nationality))],
            'work_email' => ['nullable', 'email', 'max:160'],
            'previous_employee_no' => ['nullable', 'string', 'max:30'],
            'personal_phone' => ['nullable', 'string', 'max:40'],
            'emergency_contact' => ['nullable', 'string', 'max:160'],
        ]);

        $this->files->savePersonal($member, $input, $request->user());

        return $this->back($member, 'personal')->with('hr_status', $member->fresh()->name.'\'s personal details are saved.');
    }

    public function saveBank(Request $request, User $member): RedirectResponse
    {
        $this->authorizeHr($member);
        abort_unless($this->pay->canSee($request->user(), $member), 403);

        if ($refused = $this->ownRefused($request, $member)) {
            return $refused;
        }

        $input = $request->validate([
            'bank_name' => ['nullable', 'string', 'max:120'],
            'bank_account' => ['nullable', 'string', 'max:60'],
            'iban' => ['nullable', 'string', 'max:42', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! BankFiles::validIban((string) $value)) {
                    $fail('That IBAN is not valid: check the letters and digits.');
                }
            }],
            'bank_routing_code' => ['nullable', 'digits:9'],
            'labour_card_no' => ['nullable', 'regex:/\A\d{14}\z/'],
        ], ['labour_card_no.regex' => 'The labour card or person id is 14 digits.', 'bank_routing_code.digits' => 'A bank routing code is 9 digits.']);

        if (($input['iban'] ?? null) !== null) {
            $input['iban'] = strtoupper((string) preg_replace('/\s+/', '', $input['iban']));
        }

        $this->files->saveBank($member, $input + ['bank_name' => null, 'bank_account' => null, 'iban' => null, 'bank_routing_code' => null, 'labour_card_no' => null], $request->user());

        return $this->back($member, 'bank')->with('hr_status', $member->name.'\'s bank details are saved.');
    }

    public function storePay(Request $request, User $member): RedirectResponse
    {
        $this->authorizeHr($member);
        abort_unless($this->pay->canSee($request->user(), $member), 403);

        $input = $request->validate(self::PAY_RULES, ['reason.required' => 'Say what the pay change is for: joining, yearly review, promotion.']);

        try {
            $pay = $this->pay->record($member, $input, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back($member, 'pay')->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->back($member, 'pay')->with('hr_status', $member->name.'\'s pay from '.$pay->effective_on->format('j M Y').' is recorded.');
    }

    public function storeDependant(Request $request, User $member): RedirectResponse
    {
        abort_if($member->role?->isMachine(), 404);
        abort_unless($this->files->canKeepDependants($request->user(), $member), 403);

        $this->files->saveDependant($member, null, $this->dependantInput($request), $request->user());

        return $this->back($member, 'dependants')->with('hr_status', 'The dependant is added.');
    }

    public function updateDependant(Request $request, EmployeeDependant $employeeDependant): RedirectResponse
    {
        $person = $employeeDependant->user()->firstOrFail();
        abort_unless($this->files->canKeepDependants($request->user(), $person), 403);

        $this->files->saveDependant($person, $employeeDependant, $this->dependantInput($request), $request->user());

        return $this->back($person, 'dependants')->with('hr_status', 'The dependant is saved.');
    }

    public function destroyDependant(Request $request, EmployeeDependant $employeeDependant): RedirectResponse
    {
        $person = $employeeDependant->user()->firstOrFail();
        abort_unless($this->files->canKeepDependants($request->user(), $person), 403);

        $this->files->removeDependant($employeeDependant, $request->user());

        return $this->back($person, 'dependants')->with('hr_status', 'The dependant is removed.');
    }

    /** @return array{name: string, relation: string, date_of_birth?: string|null, is_nominee?: mixed} */
    private function dependantInput(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'relation' => ['required', Rule::in(array_keys(EmployeeDependant::RELATIONS))],
            'date_of_birth' => ['nullable', 'date', 'before_or_equal:today'],
            'is_nominee' => ['nullable', 'boolean'],
        ]);
    }

    /** HR at all, then HR for this person. */
    private function authorizeHr(User $member): void
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_if($member->role?->isMachine(), 404);
        $this->access->authorizePerson(request()->user(), $member);
    }

    /**
     * Who may be named as someone's second line: active staff HR looks after, plus whoever is named now.
     *
     * @return Collection<int, User>
     */
    private function pickableStaff(User $viewer, User $member, ?int $current = null): Collection
    {
        $current ??= $member->employeeProfile?->dotted_line_id;

        $scope = $this->access->managed($viewer);

        return User::query()
            ->where(fn ($people) => $people
                ->where(fn ($inScope) => $scope->constrainUsers(Departments::staff($inScope)))
                ->when($current !== null, fn ($withCurrent) => $withCurrent->orWhere('users.id', $current)))
            ->whereKeyNot($member->id)
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * Saves the department and the manager the person reports to, when the form sent them.
     *
     * @param  array<string, mixed>  $input
     */
    private function saveLine(User $member, array $input, User $actor): void
    {
        $changes = [];

        foreach (['department_id', 'reports_to_id'] as $field) {
            if (array_key_exists($field, $input)) {
                $value = $input[$field] === null ? null : (int) $input[$field];

                if ($value !== $member->{$field}) {
                    $changes[$field] = $value;
                }
            }
        }

        if ($changes === []) {
            return;
        }

        $before = array_intersect_key($member->only(['department_id', 'reports_to_id']), $changes);
        $member->forceFill($changes)->save();
        app(AuditLogger::class)->record('employee_line_saved', $actor, 'user', $member->id, $before, $changes);
    }

    /** Whether $managerId already reports to $personId, directly or further up the line. */
    private function reportsUpTo(int $managerId, int $personId): bool
    {
        $seen = [];

        for ($id = $managerId; $id !== null && ! isset($seen[$id]); $id = User::query()->whereKey($id)->value('reports_to_id')) {
            if ($id === $personId) {
                return true;
            }

            $seen[$id] = true;
        }

        return false;
    }

    /** Sends someone in HR who may no longer keep their own file to the form that asks their manager. */
    private function ownRefused(Request $request, User $member): ?RedirectResponse
    {
        return $this->ownRecord->mayKeep($request->user(), $member)
            ? null
            : $this->back($member, 'change-requests')->with('hr_error', OwnRecord::REFUSED);
    }

    private function back(User $member, string $anchor): RedirectResponse
    {
        return redirect()->to(route('hr.people.file', $member).'#'.$anchor);
    }
}
