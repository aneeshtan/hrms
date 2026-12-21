<?php

namespace App\Http\Controllers\Hr;

use App\Hr\Access\HrScopes;
use App\Hr\Approvals\ApprovalSettings;
use App\Hr\Approvals\Delegations;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\LeaveRules\RulesAccess;
use App\Http\Controllers\Controller;
use App\Models\HrApprovalDelegation;
use App\Models\HrCompany;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Approvals, a page under Leave rules (Manage HR): per company, the steps a leave request goes through, when the
 * department head approves a trip, and reminders and escalations for manager-step approvals; and the delegations of
 * the people HR looks after, which HR may end or name. HR for the whole group sets the group default and any company;
 * HR for a company with all its branches sets that company only. Everyone names their own delegate from HR Centre.
 */
class ApprovalsController extends Controller
{
    public function __construct(
        private readonly ApprovalSettings $settings,
        private readonly Delegations $delegations,
        private readonly HrAccess $access,
        private readonly RulesAccess $rulesAccess,
    ) {}

    public function index(Request $request, HrScopes $scopes): View
    {
        Gate::authorize(HrAccess::PERMISSION);
        $actor = $request->user();
        $group = $this->access->managesGroup($actor);
        $companies = ($group ? HrCompany::query()->orderBy('name')->get() : $scopes->companiesFor($actor))
            ->filter(fn (HrCompany $company): bool => $this->rulesAccess->managesWholeCompany($actor, $company->id))->values();
        $companyId = $request->filled('company') ? $request->integer('company') : null;

        if ($companyId === null && ! $group) {
            $companyId = $companies->first()?->id;
        }

        abort_if($companyId !== null && ! $companies->contains('id', $companyId), 403);
        $this->settings->forget();

        $own = $this->settings->own($companyId);
        $namedIds = collect($own[ApprovalSettings::LEAVE]['steps'] ?? [])->pluck('person_id')->filter()->all();

        return view('hr.approvals.index', [
            'managesGroup' => $group,
            'companies' => $companies,
            'companyId' => $companyId,
            'company' => $companies->firstWhere('id', $companyId),
            'own' => $own,
            'effective' => collect(ApprovalSettings::SECTIONS)->mapWithKeys(fn (string $section): array => [$section => $this->settings->effective($companyId, $section)])->all(),
            'inherited' => $companyId === null ? null : collect(ApprovalSettings::SECTIONS)->mapWithKeys(fn (string $section): array => [$section => $this->settings->effective(HrCompany::query()->whereKey($companyId)->value('parent_id'), $section)])->all(),
            'names' => User::query()->whereKey($namedIds)->pluck('name', 'id')->all(),
            'delegations' => $this->delegations->inScopeOf($actor),
            'today' => LeaveDesk::today(),
        ]);
    }

    /** Saves one part (leave steps, trips, escalation) for the group default or one company; "inherit" clears it. */
    public function save(Request $request, string $section): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_unless(in_array($section, ApprovalSettings::SECTIONS, true), 404);

        $input = $request->validate([
            'company_id' => ['nullable', 'integer', Rule::exists('hr_companies', 'id')],
            'inherit' => ['nullable', 'boolean'],
            'steps' => ['nullable', 'array', 'max:'.ApprovalSettings::MAX_STEPS],
            'steps.*.type' => ['nullable', Rule::in(array_keys(ApprovalSettings::STEP_TYPES))],
            'steps.*.person_id' => ['nullable', 'integer'],
            'steps.*.over_days' => ['nullable', 'numeric', 'min:0', 'max:365'],
            'head' => ['nullable', Rule::in(array_keys(ApprovalSettings::TRIP_HEAD_MODES))],
            'over_usd' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'remind_after' => ['nullable', 'integer', 'min:1', 'max:60'],
            'escalate_after' => ['nullable', 'integer', 'min:1', 'max:60'],
            'target' => ['nullable', Rule::in(array_keys(ApprovalSettings::TARGETS))],
        ]);
        $companyId = isset($input['company_id']) ? (int) $input['company_id'] : null;
        abort_unless($this->settings->mayChange($request->user(), $companyId), 403);

        $value = ($input['inherit'] ?? false) ? null : match ($section) {
            ApprovalSettings::LEAVE => ['steps' => $input['steps'] ?? []],
            ApprovalSettings::TRIPS => ['head' => $input['head'] ?? ApprovalSettings::TRIP_HEAD_DEFAULT, 'over_usd' => $input['over_usd'] ?? null],
            default => ['remind_after' => $input['remind_after'] ?? null, 'escalate_after' => $input['escalate_after'] ?? null, 'target' => $input['target'] ?? ApprovalSettings::HR],
        };
        $back = redirect()->to(route('hr.leave-rules.approvals', array_filter(['company' => $companyId])).'#'.$section);

        try {
            $this->settings->save($companyId, $section, $value, $request->user());
        } catch (LeaveDenied $denied) {
            return $back->with('hr_error', $denied->getMessage())->withInput();
        }

        return $back->with('hr_status', match ($section) {
            ApprovalSettings::LEAVE => 'The leave approval steps are saved.',
            ApprovalSettings::TRIPS => 'The trip approval rule is saved.',
            default => 'The reminder and escalation settings are saved.',
        });
    }

    /**
     * Names a delegate: for oneself (from HR Centre), or by HR for someone they look after (from this page).
     */
    public function storeDelegation(Request $request): RedirectResponse
    {
        $actor = $request->user();
        $input = $request->validate([
            'delegator_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'delegate_id' => ['required', 'integer'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:200'],
            'from' => ['nullable', Rule::in(['centre', 'approvals'])],
        ], ['delegate_id.required' => 'Choose who decides for you.']);

        $delegator = isset($input['delegator_id']) ? User::query()->findOrFail((int) $input['delegator_id']) : $actor;
        abort_unless($this->delegations->mayManageFor($actor, $delegator), 403);
        $back = $this->backTo($input['from'] ?? 'centre');

        try {
            $delegation = $this->delegations->name($delegator, (int) $input['delegate_id'], $input['starts_on'], $input['ends_on'], $input['note'] ?? null, $actor);
        } catch (LeaveDenied $denied) {
            return $back->with('hr_error', $denied->getMessage())->withInput();
        }

        return $back->with('hr_status', $delegation->delegate?->name.' decides for '.($delegator->id === $actor->id ? 'you' : $delegator->name).' from '.$delegation->starts_on->format('j M Y').' to '.$delegation->ends_on->format('j M Y').'.');
    }

    public function endDelegation(Request $request, HrApprovalDelegation $hrApprovalDelegation): RedirectResponse
    {
        $delegator = $hrApprovalDelegation->delegator;
        abort_unless($delegator !== null && $this->delegations->mayManageFor($request->user(), $delegator), 403);
        $back = $this->backTo((string) $request->input('from', 'centre'));

        try {
            $this->delegations->end($hrApprovalDelegation, $request->user());
        } catch (LeaveDenied $denied) {
            return $back->with('hr_error', $denied->getMessage());
        }

        return $back->with('hr_status', 'The delegation to '.$hrApprovalDelegation->delegate?->name.' is ended.');
    }

    private function backTo(string $from): RedirectResponse
    {
        return $from === 'approvals'
            ? redirect()->to(route('hr.leave-rules.approvals').'#delegations')
            : redirect()->to(route('hr.index').'#delegation');
    }
}
