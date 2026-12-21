<?php

namespace App\Http\Controllers\Hr;

use App\Auth\Role;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Movements\ChangeRequests;
use App\Hr\Movements\CustomFields;
use App\Hr\Movements\History;
use App\Hr\Movements\Movements;
use App\Hr\Org\Organisation;
use App\Hr\Org\Pay;
use App\Hr\Org\Positions;
use App\Hr\OwnRecord;
use App\Hr\Payroll\PayAccess;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\EmployeeChangeRequest;
use App\Models\EmployeeDependant;
use App\Models\EmployeeMovement;
use App\Models\EmployeeProfile;
use App\Models\HrCustomField;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The Movements page and what hangs from it: movements HR prepares and approves, the extra fields HR adds to staff
 * files, and the changes people ask HR to make to their own file. Everything is for people with Manage HR, except
 * that a person sends and withdraws their own change requests.
 */
class MovementController extends Controller
{
    public function __construct(
        private readonly HrAccess $access,
        private readonly Movements $movements,
        private readonly History $history,
        private readonly CustomFields $customFields,
        private readonly ChangeRequests $changeRequests,
        private readonly Organisation $organisation,
        private readonly Pay $pay,
        private readonly OwnRecord $ownRecord,
        private readonly PayAccess $payAccess,
        private readonly Positions $positions,
    ) {}

    public function index(Request $request): View
    {
        Gate::authorize(HrAccess::PERMISSION);
        $viewer = $request->user();
        $today = LeaveDesk::today();

        $load = fn (string $status, string $order, string $page) => $this->movements->constrain(EmployeeMovement::query(), $viewer)
            ->where('status', $status)
            ->with(['user:id,name', 'user.employeeProfile', 'maker:id,name', 'decider:id,name'])
            ->orderBy($order, $status === EmployeeMovement::APPLIED ? 'desc' : 'asc')
            ->orderBy('id')
            ->paginate($status === EmployeeMovement::APPLIED ? 30 : 50, ['*'], $page)
            ->withQueryString();

        $scope = $this->access->managed($viewer);
        $people = $scope->constrainUsers(User::query())
            ->where(fn ($query) => $query->whereNull('role')->orWhere('role', '!=', Role::MachineService->value))
            ->whereKeyNot($viewer->id)
            ->orderBy('name')
            ->get(['id', 'name', 'is_active']);

        $member = $request->integer('member') === $viewer->id ? null : $people->firstWhere('id', $request->integer('member'));
        $member = $member === null ? null : User::query()->with('employeeProfile')->find($member->id);
        $seesMemberPay = $member !== null && $this->payAccess->coversPerson($viewer, $member);
        $changeRequests = $scope->constrainByUser(EmployeeChangeRequest::query())
            ->where('status', EmployeeChangeRequest::PENDING)
            ->with('user.employeeProfile')
            ->orderBy('id')
            ->paginate(50, ['*'], 'requests')
            ->withQueryString();
        $changeRequests->setCollection($changeRequests->getCollection()->map(fn (EmployeeChangeRequest $changeRequest): array => [
            'request' => $changeRequest, 'lines' => $this->changeRequests->lines($changeRequest, $viewer), 'blocked' => $this->changeRequests->blocked($changeRequest, $viewer),
        ]));

        return view('hr.movements.index', [
            'today' => $today,
            'viewer' => $viewer,
            'waiting' => $this->rows($load(EmployeeMovement::PENDING, 'effective_on', 'waiting'), $viewer),
            'scheduled' => $this->rows($load(EmployeeMovement::APPROVED, 'effective_on', 'scheduled'), $viewer),
            'applied' => $this->rows($load(EmployeeMovement::APPLIED, 'applied_at', 'applied'), $viewer),
            'changeRequests' => $changeRequests,
            'people' => $people,
            'member' => $member,
            'memberLeft' => $member !== null && $this->movements->hasLeft($member),
            'current' => $member === null ? [] : $this->movements->current($member),
            'seesMemberPay' => $seesMemberPay,
            'currentPay' => $seesMemberPay ? $this->pay->current($member) : null,
            'companies' => $this->organisation->companies()->values(),
            'grades' => $this->organisation->grades()->values(),
            'costCentres' => $this->organisation->costCentres(),
            'departments' => Department::query()->active()->ordered()->get(['id', 'name']),
            'staff' => $people->where('is_active', true)->values(),
            'positions' => $this->positions->inUse() ? $this->positions->choicesFor($viewer, $member === null ? null : ($this->movements->current($member)['position_id'] ?? null)) : collect(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'member' => ['required', 'integer', Rule::exists('users', 'id')],
            'kind' => ['required', Rule::in(array_keys(EmployeeMovement::KINDS))],
            'effective_on' => ['required', 'date', 'after:-10 years', 'before:+2 years'],
            'reason' => ['required', 'string', 'max:300'],
            'company_id' => ['nullable', 'integer', Rule::exists('hr_companies', 'id')],
            'grade_id' => ['nullable', 'integer', Rule::exists('hr_grades', 'id')],
            'cost_centre_id' => ['nullable', 'integer', Rule::exists('hr_cost_centres', 'id')],
            'designation' => ['nullable', 'string', 'max:120'],
            'employment_type' => ['nullable', Rule::in(array_keys(EmployeeProfile::EMPLOYMENT_TYPES))],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->whereNull('archived_at')],
            'reports_to_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'dotted_line_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'hr_partner_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'position_id' => ['nullable', 'integer', Rule::exists('hr_positions', 'id')],
            'pay_currency' => ['nullable', 'string', 'alpha', 'size:3'],
            'pay_basic' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'pay_housing' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'pay_transport' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'pay_other' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'new_employee_no' => ['nullable', 'boolean'],
        ], ['reason.required' => 'Say why: what was decided, and by whom.']);

        $member = User::query()->findOrFail($input['member']);
        abort_if($member->role?->isMachine(), 404);

        $fields = [];

        foreach (Movements::fields() as $field) {
            if ($request->has($field)) {
                $fields[$field] = $input[$field] ?? null;
            }
        }

        try {
            $movement = $this->movements->raise($member, [
                'kind' => $input['kind'],
                'effective_on' => $input['effective_on'],
                'reason' => $input['reason'],
                'fields' => $fields,
                'pay' => ($input['pay_basic'] ?? null) === null ? null : [
                    'currency' => $input['pay_currency'] ?? null,
                    'basic' => $input['pay_basic'],
                    'housing' => $input['pay_housing'] ?? null,
                    'transport' => $input['pay_transport'] ?? null,
                    'other' => $input['pay_other'] ?? null,
                ],
                'new_employee_no' => (bool) ($input['new_employee_no'] ?? false),
            ], $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.movements.index', ['member' => $member->id]).'#raise')->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->back('waiting')->with('hr_status', $movement->kindLabel().' for '.$member->name.' is prepared. Someone else in HR, or an administrator, approves it.');
    }

    public function decide(Request $request, EmployeeMovement $employeeMovement): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'action' => ['required', Rule::in(['approve', 'decline', 'cancel'])],
            'note' => ['nullable', 'required_if:action,decline', 'string', 'max:300'],
        ], ['note.required_if' => 'Say why you are declining it.']);

        try {
            $status = match ($input['action']) {
                'approve' => $this->movements->approve($employeeMovement, $input['note'] ?? null, $request->user())->status === EmployeeMovement::APPLIED
                    ? 'The movement is approved and applied to the staff file.'
                    : 'The movement is approved. It reaches the staff file on '.$employeeMovement->effective_on->format('j M Y').'.',
                'decline' => $this->movements->decline($employeeMovement, $input['note'], $request->user()) ? 'The movement is declined.' : '',
                'cancel' => $this->movements->cancel($employeeMovement, $request->user()) ? 'The movement is cancelled.' : '',
            };
        } catch (LeaveDenied $denied) {
            return $this->back('waiting')->with('hr_error', $denied->getMessage());
        }

        return $this->back('waiting')->with('hr_status', $status);
    }

    public function storeField(Request $request): RedirectResponse
    {
        return $this->saveField($request, null);
    }

    public function updateField(Request $request, HrCustomField $hrCustomField): RedirectResponse
    {
        return $this->saveField($request, $hrCustomField);
    }

    /** HR fills in a person's values of the extra fields. */
    public function saveValues(Request $request, User $member): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_if($member->role?->isMachine(), 404);
        $this->access->authorizePerson($request->user(), $member);

        if (! $this->ownRecord->mayKeep($request->user(), $member)) {
            return $this->file($member, 'more-details')->with('hr_error', 'Someone else in HR, or an administrator, changes these details for you.');
        }

        $input = $request->validate(['values' => ['present', 'array'], 'values.*' => ['nullable', 'string', 'max:200']]);

        try {
            $this->customFields->saveValues($member, $input['values'], $request->user());
        } catch (LeaveDenied $denied) {
            return $this->file($member, 'more-details')->with('hr_error', $denied->getMessage());
        }

        return $this->file($member, 'more-details')->with('hr_status', $member->name.'\'s details are saved.');
    }

    /** A person asks HR to change their own details. */
    public function storeChangeRequest(Request $request, User $member): RedirectResponse
    {
        abort_unless($request->user()->id === $member->id, 403);

        $kind = $request->validate(['kind' => ['required', Rule::in($this->changeRequests->kindsFor($member))]])['kind'];
        $input = $request->validate(match ($kind) {
            'personal' => [
                'work_email' => ['nullable', 'email', 'max:160'],
                'marital_status' => ['nullable', Rule::in(array_keys(EmployeeProfile::MARITAL_STATUSES))],
                'nationality' => ['nullable', Rule::in(EmployeeProfile::nationalitiesFor($member->employeeProfile?->nationality))],
                'date_of_birth' => ['nullable', 'date', 'before:today'],
                'gender' => ['nullable', Rule::in(array_keys(EmployeeProfile::GENDERS))],
            ],
            'bank' => [
                'bank_name' => ['required', 'string', 'max:120'],
                'bank_account' => ['required', 'string', 'max:60'],
            ],
            'dependant' => [
                'action' => ['required', Rule::in(['add', 'change', 'remove'])],
                'dependant_id' => ['nullable', 'required_unless:action,add', 'integer'],
                'name' => ['nullable', 'required_unless:action,remove', 'string', 'max:120'],
                'relation' => ['nullable', 'required_unless:action,remove', Rule::in(array_keys(EmployeeDependant::RELATIONS))],
                'date_of_birth' => ['nullable', 'date', 'before_or_equal:today'],
                'is_nominee' => ['nullable', 'boolean'],
            ],
            'job' => [
                'company_id' => ['nullable', 'integer', Rule::exists('hr_companies', 'id')],
                'grade_id' => ['nullable', 'integer', Rule::exists('hr_grades', 'id')],
                'cost_centre_id' => ['nullable', 'integer', Rule::exists('hr_cost_centres', 'id')],
                'designation' => ['nullable', 'string', 'max:120'],
                'employment_type' => ['required', Rule::in(array_keys(EmployeeProfile::EMPLOYMENT_TYPES))],
                'dotted_line_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true), Rule::notIn([$member->id])],
                'hr_partner_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true), Rule::notIn([$member->id])],
                'employee_no' => ['nullable', 'string', 'max:20', Rule::unique('employee_profiles', 'employee_no')->ignore($member->id, 'user_id')],
                'joined_on' => ['nullable', 'date'],
                'probation_ends_on' => ['nullable', 'date'],
                'annual_leave_days' => ['nullable', 'numeric', 'min:0', 'max:99'],
            ],
            'pay' => StaffFileController::PAY_RULES,
        }, ['reason.required' => 'Say what the pay change is for: yearly review, promotion.']);

        try {
            $this->changeRequests->propose($member, $kind, $input, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->file($member, 'change-requests')->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->file($member, 'change-requests')->with('hr_status', 'Your request is sent to '.$this->changeRequests->goesTo($member).'. Your file changes when it is approved.');
    }

    /** HR, or the manager of someone in HR, approves or declines a change request; the person who asked withdraws it. */
    public function decideChangeRequest(Request $request, EmployeeChangeRequest $employeeChangeRequest): RedirectResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['approve', 'decline', 'withdraw'])],
            'note' => ['nullable', 'required_if:action,decline', 'string', 'max:300'],
            'from' => ['nullable', Rule::in(['centre', 'movements'])],
        ], ['note.required_if' => 'Say why you are declining it.']);

        $actor = $request->user();
        $person = $employeeChangeRequest->user()->firstOrFail();

        if ($input['action'] === 'withdraw') {
            abort_unless($actor->id === $person->id, 403);
            $back = $this->file($person, 'change-requests');
        } else {
            $managesHr = $this->access->managesPerson($actor, $person);
            abort_unless($managesHr || $this->changeRequests->managerFor($person)?->id === $actor->id, 403);
            $back = $managesHr && ($input['from'] ?? null) !== 'centre' ? $this->back('change-requests') : redirect()->to(route('hr.index').'#decide-changes');
        }

        try {
            $status = match ($input['action']) {
                'approve' => $this->changeRequests->approve($employeeChangeRequest, $input['note'] ?? null, $actor) ? $person->name.'\'s file is updated.' : '',
                'decline' => $this->changeRequests->decline($employeeChangeRequest, $input['note'], $actor) ? 'The request is declined and '.$person->name.' is told why.' : '',
                'withdraw' => $this->changeRequests->withdraw($employeeChangeRequest, $actor) ? 'Your request is withdrawn.' : '',
            };
        } catch (LeaveDenied $denied) {
            return $back->with('hr_error', $denied->getMessage());
        }

        return $back->with('hr_status', $status);
    }

    private function saveField(Request $request, ?HrCustomField $field): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'label' => ['required', 'string', 'max:80'],
            'key' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_ -]+$/'],
            'type' => ['required', Rule::in(array_keys(HrCustomField::TYPES))],
            'options' => ['nullable', 'string', 'max:2000'],
            'country' => ['nullable', 'string', 'alpha', 'size:2'],
            'company_id' => ['nullable', 'integer', Rule::exists('hr_companies', 'id')],
            'is_sensitive' => ['nullable', 'boolean'],
            'is_required' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ], ['country.size' => 'Use the two-letter country code, e.g. AE, IN, RU, BR.']);

        $input = [
            ...$input,
            'options' => $input['options'] ?? '',
            'country' => $input['country'] ?? null,
            'company_id' => $input['company_id'] ?? null,
            'is_sensitive' => (bool) ($input['is_sensitive'] ?? false),
            'is_required' => (bool) ($input['is_required'] ?? false),
            'is_active' => (bool) ($input['is_active'] ?? ($field === null ? true : $field->is_active)),
            'sort_order' => (int) ($input['sort_order'] ?? 0),
        ];

        $back = redirect()->to(route('hr.organisation.index').'#custom-fields');

        try {
            $saved = $this->customFields->saveField($field, $input, $request->user());
        } catch (LeaveDenied $denied) {
            return $back->with('hr_error', $denied->getMessage())->withInput();
        }

        return $back->with('hr_status', $saved->label.' is '.($field === null ? 'added' : 'saved').'.');
    }

    /**
     * A page of movements with their changes in readable labels, and whether this viewer may approve each. New pay is
     * shown only to someone who sees the person's pay (or, for a transfer, the pay of the receiving company).
     *
     * @param  LengthAwarePaginator<int, EmployeeMovement>  $movements
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function rows(LengthAwarePaginator $movements, User $viewer): LengthAwarePaginator
    {
        $rows = array_map(function (array $row) use ($viewer): array {
            $seesPay = $row['pay'] === null || $this->movements->seesPayOf($viewer, $row['movement']);

            return [
                ...$row,
                'pay' => $seesPay ? $row['pay'] : null,
                'payHidden' => ! $seesPay,
                'canApprove' => $this->movements->canApprove($viewer, $row['movement']),
            ];
        }, $this->history->describe($movements->getCollection(), true));

        return $movements->setCollection(collect($rows));
    }

    private function back(string $anchor): RedirectResponse
    {
        return redirect()->to(route('hr.movements.index').'#'.$anchor);
    }

    private function file(User $member, string $anchor): RedirectResponse
    {
        return redirect()->to(route('hr.people.file', $member).'#'.$anchor);
    }
}
