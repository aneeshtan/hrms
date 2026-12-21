<?php

namespace App\Http\Controllers\Hr;

use App\Documents\InvalidDocument;
use App\Hr\Access\PersonChoices;
use App\Hr\Exits\ExitOverview;
use App\Hr\Exits\ExitRules;
use App\Hr\Exits\Separations;
use App\Hr\Exits\Settlements;
use App\Hr\Helpdesk\RequestsOverview;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Org\Organisation;
use App\Hr\Payroll\PayAccess;
use App\Http\Controllers\Controller;
use App\Models\HrSeparation;
use App\Models\User;
use App\Team\Departments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resignation & exit: a person resigns and follows their resignation, a manager acknowledges their team's, and HR
 * accepts resignations, prepares and approves terminations, runs the final settlement and records the exit interview.
 */
class ExitController extends Controller
{
    public function __construct(
        private readonly Separations $separations,
        private readonly Settlements $settlements,
        private readonly ExitRules $rules,
        private readonly HrAccess $access,
        private readonly PayAccess $payAccess,
    ) {}

    /** The Resignation & exit tab of the HR requests page, opened on that tab. */
    public function index(Request $request, RequestsOverview $requests, ExitOverview $exits): View
    {
        return view('hr.helpdesk.index', $requests->for($request) + ['exit' => $exits->for($request->user()), 'startTab' => 'tab-exit']);
    }

    public function store(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'reason_category' => ['required', Rule::in(array_keys(HrSeparation::REASONS))],
            'note' => ['nullable', 'string', 'max:2000'],
            'requested_last_day' => ['required', 'date', 'after_or_equal:'.LeaveDesk::today()->toDateString()],
        ], ['requested_last_day.after_or_equal' => 'The last working day you ask for cannot be in the past.']);

        try {
            $this->separations->resign($request->user(), $input);
        } catch (LeaveDenied $denied) {
            return $this->toIndex()->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->toIndex('my-resignation')->with('hr_status', 'Your resignation is submitted. Your manager and HR are told, and you are told in the bell when HR accepts it.');
    }

    public function withdraw(Request $request, HrSeparation $separation): RedirectResponse
    {
        abort_unless($separation->user_id === $request->user()->id && $separation->isResignation(), 403);

        return $this->attempt(fn () => $this->separations->withdraw($separation, $request->user()), $this->toIndex('my-resignation'), 'Your resignation is withdrawn.');
    }

    public function acknowledge(Request $request, HrSeparation $separation): RedirectResponse
    {
        abort_unless($this->separations->canAcknowledge($request->user(), $separation), 403);

        $input = $request->validate(['comment' => ['nullable', 'string', 'max:500']]);
        $back = $this->access->manages($request->user()) ? redirect()->route('hr.exits.show', $separation) : $this->toIndex('team');

        return $this->attempt(fn () => $this->separations->acknowledge($separation, $input['comment'] ?? null, $request->user()), $back, 'Acknowledged. HR agrees the last working day next.');
    }

    public function show(HrSeparation $separation, Organisation $organisation): View
    {
        Gate::authorize(HrAccess::PERMISSION);
        $viewer = request()->user();
        abort_if($separation->user_id === $viewer->id, 403);
        $this->access->authorizePerson($viewer, $separation->user()->firstOrFail());

        $separation->load('user.employeeProfile', 'user.reportsTo:id,name,is_active', 'creator:id,name', 'acknowledger:id,name', 'decider:id,name', 'closer:id,name', 'interviewer:id,name', 'evidence', 'settlement.preparer:id,name', 'settlement.finaliser:id,name');
        $settlement = $separation->settlement;
        $company = $organisation->companyOf($separation->user);

        return view('hr.exits.show', [
            'separation' => $separation,
            'person' => $separation->user,
            'company' => $company,
            'ruleCountry' => $this->rules->for($company?->country)[0],
            'settlement' => $settlement,
            'lines' => $settlement?->lineItems() ?? [],
            'missing' => $this->settlements->missing($separation),
            'seesPay' => $this->payAccess->coversPerson($viewer, $separation->user),
            'canApprove' => $this->separations->canApprove($viewer, $separation),
            'canFinalise' => $settlement !== null && $this->settlements->canFinalise($viewer, $settlement),
            'hasChecklist' => $separation->user->employeeTasks()->where('kind', 'offboarding')->exists(),
            'staff' => $this->interviewers($viewer, $separation->user),
            'today' => LeaveDesk::today(),
        ]);
    }

    public function accept(Request $request, HrSeparation $separation): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'last_working_day' => ['required', 'date'],
            'notice_change' => ['nullable', Rule::in(array_keys(HrSeparation::NOTICE_CHANGES))],
            'notice_change_reason' => ['nullable', 'string', 'max:300'],
            'notice_pay_days' => ['nullable', 'integer', 'between:0,366'],
            'notice_pay_direction' => ['nullable', Rule::in(['pay', 'deduct'])],
        ]);
        $input['notice_pay_days'] = $this->signedDays($input);

        return $this->attempt(fn () => $this->separations->accept($separation, $input, $request->user()), redirect()->route('hr.exits.show', $separation),
            'The resignation is accepted, the last working day is on the employee file and the exit checklist is started. '.$separation->user?->name.' is told.');
    }

    public function terminate(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'member' => ['required', 'integer'],
            'kind' => ['required', Rule::in(array_keys(array_diff_key(HrSeparation::KINDS, [HrSeparation::RESIGNATION => true, HrSeparation::TRANSFER => true])))],
            'reason' => ['required', 'string', 'max:3000'],
            'evidence_note' => ['required', 'string', 'max:3000'],
            'last_working_day' => ['required', 'date'],
            'notice_pay_days' => ['nullable', 'integer', 'between:0,366'],
            'notice_pay_direction' => ['nullable', Rule::in(['pay', 'deduct'])],
            'evidence' => ['required', 'array', 'min:1', 'max:5'],
            'evidence.*' => ['file', 'mimes:pdf,jpg,jpeg,png', 'max:'.(int) ceil(config('hr.documents.max_bytes') / 1024)],
        ], ['evidence.required' => 'Attach at least one file of written evidence.']);
        $input['notice_pay_days'] = $this->signedDays($input);

        $person = Departments::staff(User::query())->findOrFail((int) $input['member']);

        try {
            $separation = $this->separations->prepare($person, $input, array_values($request->file('evidence', [])), $request->user());
        } catch (LeaveDenied|InvalidDocument $denied) {
            return $this->toIndex('terminate')->with('hr_error', $denied->getMessage())->withInput();
        }

        return redirect()->route('hr.exits.show', $separation)->with('hr_status', 'Prepared. It now needs a second person in HR, or an administrator, to approve it. '.$person->name.' is not told by the system.');
    }

    public function evidence(Request $request, HrSeparation $separation): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $request->validate(['evidence' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.(int) ceil(config('hr.documents.max_bytes') / 1024)]]);

        return $this->attempt(fn () => $this->separations->addEvidence($separation, $request->file('evidence'), $request->user()), redirect()->route('hr.exits.show', $separation), 'The file is kept with the evidence.');
    }

    public function approve(Request $request, HrSeparation $separation): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        return $this->attempt(fn () => $this->separations->approve($separation, $request->user()), redirect()->route('hr.exits.show', $separation),
            'Approved. The last working day is on the employee file. Tell the person yourself, then start the exit checklist.');
    }

    public function cancel(Request $request, HrSeparation $separation): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate(['reason' => ['required', 'string', 'max:300']], ['reason.required' => 'Say why it is cancelled.']);

        return $this->attempt(fn () => $this->separations->cancel($separation, $input['reason'], $request->user()), redirect()->route('hr.exits.show', $separation), 'Cancelled.');
    }

    public function checklist(Request $request, HrSeparation $separation): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_if($separation->user_id === $request->user()->id, 403);
        $this->access->authorizePerson($request->user(), $separation->user()->firstOrFail());

        return $this->attempt(function () use ($separation, $request): void {
            $this->separations->startOffboarding($separation, $request->user());
        }, redirect()->route('hr.exits.show', $separation), 'The exit checklist is on HR Centre.');
    }

    public function interview(Request $request, HrSeparation $separation, PersonChoices $choices): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'interview_on' => ['required', 'date'],
            'interviewer_id' => ['required', 'integer', $choices->colleague($separation->user_id)],
            'interview_summary' => ['required', 'string', 'max:5000'],
            'rehire_eligible' => ['required', 'boolean'],
        ]);

        return $this->attempt(fn () => $this->separations->recordInterview($separation, $input, $request->user()), redirect()->to(route('hr.exits.show', $separation).'#interview'), 'The exit interview is recorded.');
    }

    public function calculate(Request $request, HrSeparation $separation): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        return $this->attempt(fn () => $this->settlements->calculate($separation, $request->user()), $this->toSettlement($separation), 'The settlement is worked out as a draft. Check each line, then ask a second person to finalise it.');
    }

    public function updateSettlement(Request $request, HrSeparation $separation): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_if($separation->settlement === null, 404);

        $input = $request->validate([
            'lines' => ['nullable', 'array'],
            'lines.*.days' => ['nullable', 'numeric', 'between:0,99999'],
            'lines.*.amount' => ['nullable', 'numeric', 'between:-99999999,99999999'],
            'others' => ['nullable', 'array', 'max:'.Settlements::MAX_OTHER_LINES],
            'others.*.label' => ['nullable', 'string', 'max:120'],
            'others.*.amount' => ['nullable', 'numeric', 'between:0,99999999'],
            'others.*.direction' => ['nullable', Rule::in(['add', 'deduct'])],
        ]);

        return $this->attempt(fn () => $this->settlements->update($separation->settlement, $input['lines'] ?? [], array_values($input['others'] ?? []), $request->user()), $this->toSettlement($separation), 'The draft is saved.');
    }

    public function finalise(Request $request, HrSeparation $separation): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_if($separation->settlement === null, 404);

        return $this->attempt(fn () => $this->settlements->finalise($separation->settlement, $request->user()), $this->toSettlement($separation), 'The settlement is finalised and locked. The statement can be downloaded.');
    }

    public function download(Request $request, HrSeparation $separation): Response
    {
        Gate::authorize(HrAccess::PERMISSION);

        abort_if($separation->user_id === $request->user()->id, 403);
        $this->payAccess->authorizePerson($request->user(), $separation->user()->firstOrFail());
        $settlement = $separation->settlement;
        abort_if($settlement === null || ! $settlement->isFinal(), 404);
        $settlement->load('user:id,name', 'user.employeeProfile', 'preparer:id,name', 'finaliser:id,name', 'separation');

        return response($this->settlements->pdf($settlement), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$settlement->reference.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function saveRules(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'country' => ['required', 'string', 'regex:/^(default|[A-Za-z]{2})$/'],
            'leave_basis' => ['required', Rule::in(array_keys(ExitRules::BASES))],
            'leave_divisor' => ['required', 'integer', 'between:1,366'],
            'notice_divisor' => ['required', 'integer', 'between:1,366'],
            'gratuity_basis' => ['required', Rule::in(array_keys(ExitRules::BASES))],
            'gratuity_divisor' => ['required', 'integer', 'between:1,366'],
            'gratuity_tiers' => ['nullable', 'array', 'max:'.ExitRules::MAX_TIERS],
            'gratuity_tiers.*.up_to_years' => ['nullable', 'numeric', 'between:0,60'],
            'gratuity_tiers.*.days_per_year' => ['nullable', 'numeric', 'between:0,366'],
            'gratuity_min_months' => ['nullable', 'integer', 'between:0,120'],
            'gratuity_cap_months' => ['nullable', 'numeric', 'between:0,120'],
            'resignation_reduces' => ['nullable', 'boolean'],
        ], ['country.regex' => 'Give the two-letter country code, for example AE.']);
        $this->payAccess->authorizeCountry($request->user(), $input['country'] === ExitRules::DEFAULT_COUNTRY ? null : $input['country']);

        $this->rules->save($input['country'], $input, $request->user());

        return $this->toIndex('rules')->with('hr_status', 'The settlement rules for '.($input['country'] === ExitRules::DEFAULT_COUNTRY ? 'other countries' : strtoupper($input['country'])).' are saved. Drafts already worked out keep their figures until they are calculated again.');
    }

    public function saveNotice(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($request->user());

        $input = $request->validate([
            'overrides' => ['nullable', 'array', 'max:60'],
            'overrides.*.company_id' => ['nullable', 'integer', Rule::exists('hr_companies', 'id')],
            'overrides.*.grade' => ['nullable', 'string', 'max:20'],
            'overrides.*.months' => ['nullable', 'integer', 'between:0,12'],
        ]);

        $this->rules->saveNoticeOverrides(array_values($input['overrides'] ?? []), $request->user());

        return $this->toIndex('notice-rules')->with('hr_status', 'The notice periods are saved.');
    }

    public function saveAutoDisable(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($request->user());

        $on = $request->boolean('on');
        $this->rules->setAutoDisable($on, $request->user());

        return $this->toIndex('access')->with('hr_status', $on
            ? 'On. Each night, accounts are disabled the day after the last working day.'
            : 'Off. Accounts are disabled by hand on the Staff accounts page.');
    }

    /**
     * Who may be named as the exit interviewer: the staff the viewer looks after, the viewer and the person's manager.
     *
     * @return Collection<int, User>
     */
    private function interviewers(User $viewer, User $person): Collection
    {
        $scope = $this->access->managed($viewer);
        $always = array_values(array_filter([$viewer->id, $person->reports_to_id]));

        return Departments::staff(User::query())
            ->when(! $scope->isAll(), fn ($query) => $query->where(fn ($inner) => $scope->constrainUsers($inner)->orWhereIn('id', $always)))
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * Notice pay as one signed number of days: above zero paid to the person, below zero notice not served.
     *
     * @param  array<string, mixed>  $input
     */
    private function signedDays(array $input): int
    {
        $days = (int) ($input['notice_pay_days'] ?? 0);

        return ($input['notice_pay_direction'] ?? 'pay') === 'deduct' ? -$days : $days;
    }

    /** Runs an action that may be refused, and goes back with what happened. */
    private function attempt(callable $action, RedirectResponse $back, string $done): RedirectResponse
    {
        try {
            $action();
        } catch (LeaveDenied|InvalidDocument $denied) {
            return $back->with('hr_error', $denied->getMessage())->withInput();
        }

        return $back->with('hr_status', $done);
    }

    private function toIndex(string $anchor = ''): RedirectResponse
    {
        return redirect()->to(route('hr.exits.index').($anchor === '' ? '' : '#'.$anchor));
    }

    private function toSettlement(HrSeparation $separation): RedirectResponse
    {
        return redirect()->to(route('hr.exits.show', $separation).'#settlement');
    }
}
