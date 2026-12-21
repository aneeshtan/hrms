<?php

namespace App\Http\Controllers\Hr;

use App\Hr\Access\HrScopes;
use App\Hr\Access\PersonChoices;
use App\Hr\Hiring\HiringAccess;
use App\Hr\Hiring\Offers;
use App\Hr\Hiring\Pipeline;
use App\Hr\Hiring\Referrals;
use App\Hr\Hiring\Requisitions;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Org\Positions;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\EmployeeProfile;
use App\Models\HrCandidate;
use App\Models\HrCompany;
use App\Models\HrGrade;
use App\Models\HrInterviewEvaluation;
use App\Models\HrReferralReward;
use App\Models\HrRequisition;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * The Hiring page and job requisitions: raising, approving, closing, and what interviewers rate. HR works on the
 * requisitions and candidates of the companies they look after; a country or general manager reads the requisitions
 * and headcount of theirs, never a candidate.
 */
class HiringController extends Controller
{
    public function __construct(
        private readonly HiringAccess $access,
        private readonly Requisitions $requisitions,
        private readonly Offers $offers,
        private readonly Referrals $referrals,
        private readonly Pipeline $pipeline,
        private readonly HrAccess $hrAccess,
    ) {}

    public function index(Request $request, HrScopes $scopes): View
    {
        $user = $request->user();
        abort_unless($this->access->canOpen($user), 403);
        $manages = $this->access->manages($user);
        $isViewer = ! $manages && $this->access->isViewer($user);
        $managesGroup = $this->access->managesGroup($user);
        $search = trim((string) $request->query('q', ''));

        $requisitions = HrRequisition::query()
            ->with(['department:id,name', 'company:id,name', 'requester:id,name', 'hiringManager:id,name', 'managerApprover:id,name'])
            ->withCount(['applications', 'applications as hired_count' => fn ($query) => $query->where('stage', 'hired')])
            ->tap(fn ($query) => $this->reachableRequisitions($query, $user, $manages || $isViewer))
            ->latest('id')
            ->paginate(50, ['*'], 'requisitions')
            ->withQueryString()
            ->fragment('requisitions');

        $myInterviews = HrInterviewEvaluation::query()
            ->where('user_id', $user->id)
            ->with(['interview.application.candidate:id,name', 'interview.application.requisition:id,title'])
            ->latest('id')
            ->limit(100)
            ->get();

        $waiting = HrRequisition::query()
            ->with(['department:id,name', 'company:id,name', 'requester:id,name', 'hiringManager:id,name', 'managerApprover:id,name'])
            ->where('status', HrRequisition::WAITING)
            ->where('requested_by', '!=', $user->id)
            ->where(fn ($steps) => $steps
                ->where(fn ($manager) => $manager->where('approval_step', HrRequisition::STEP_MANAGER)->where('manager_approver_id', $user->id))
                ->when($manages, fn ($hr) => $hr->orWhere(fn ($hrStep) => $this->access->constrainRequisitions($hrStep->where('approval_step', HrRequisition::STEP_HR), $user))))
            ->latest('id')
            ->limit(200)
            ->get()
            ->filter(fn (HrRequisition $requisition): bool => $this->requisitions->canDecide($user, $requisition))
            ->values();

        return view('hr.hiring.index', [
            'manages' => $manages,
            'managesGroup' => $managesGroup,
            'isViewer' => $isViewer,
            'canRaise' => $this->access->canRaise($user),
            'requisitions' => $requisitions,
            'waiting' => $waiting,
            'myInterviews' => $myInterviews,
            'search' => $search,
            'candidates' => $manages
                ? $this->access->constrainCandidates(HrCandidate::query(), $user)
                    ->with(['referrer:id,name', 'applications' => fn ($applications) => $applications->whereIn('requisition_id', $this->access->constrainRequisitions(HrRequisition::query(), $user)->select('id')), 'applications.requisition:id,title'])
                    ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match
                        ->where('name', 'like', '%'.addcslashes($search, '%_\\').'%')
                        ->orWhere('email', 'like', '%'.addcslashes(mb_strtolower($search), '%_\\').'%')))
                    ->latest('id')
                    ->paginate(50, ['*'], 'candidates')
                    ->withQueryString()
                    ->fragment('candidates')
                : null,
            'rewards' => $manages
                ? HrReferralReward::query()
                    ->whereHas('application.requisition', fn ($requisition) => $this->access->constrainRequisitions($requisition, $user))
                    ->with(['referrer:id,name', 'hiredUser:id,name', 'hiredUser.employeeProfile', 'application.candidate:id,name'])
                    ->latest('id')
                    ->limit(300)
                    ->get()
                : collect(),
            'openRequisitions' => $manages ? $this->access->constrainRequisitions(HrRequisition::query()->where('status', HrRequisition::APPROVED), $user)->orderBy('title')->get(['id', 'title']) : collect(),
            'leavers' => $manages || $this->access->canRaise($user)
                ? User::query()
                    ->whereIn('id', EmployeeProfile::query()->whereNotNull('left_on')->select('user_id'))
                    ->when($manages, fn ($query) => $this->hrAccess->managed($user)->constrainUsers($query, 'id'))
                    ->orderBy('name')
                    ->get(['id', 'name'])
                : collect(),
            'departments' => Department::query()->active()->ordered()->get(['id', 'name']),
            'companies' => $manages && ! $managesGroup
                ? $scopes->companiesFor($user)->where('is_active', true)->values()
                : HrCompany::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'country', 'currency']),
            'grades' => HrGrade::query()->where('is_active', true)->orderBy('sort_order')->orderBy('code')->get(['id', 'code', 'name']),
            'templates' => $managesGroup ? $this->offers->templates() : [],
            'countries' => $managesGroup ? HrCompany::query()->distinct()->orderBy('country')->pluck('country')->filter()->values() : collect(),
            'positions' => $manages && app(Positions::class)->inUse() ? app(Positions::class)->choicesFor($user)->where('free', '>', 0)->values() : collect(),
            'rules' => $this->referrals->rules(),
            'referrals' => $this->referrals,
        ]);
    }

    public function store(Request $request, PersonChoices $choices): RedirectResponse
    {
        abort_unless($this->access->canRaise($request->user()), 403);

        $input = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->whereNull('archived_at')],
            'company_id' => ['nullable', 'integer', Rule::exists('hr_companies', 'id')],
            'grade_id' => ['nullable', 'integer', Rule::exists('hr_grades', 'id')],
            'reason' => ['required', Rule::in(array_keys(HrRequisition::REASONS))],
            'replaces_user_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'headcount' => ['required', 'integer', 'between:1,50'],
            'budget_monthly' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'description' => ['nullable', 'string', 'max:5000'],
            'location' => ['nullable', 'string', 'max:120'],
            'employment_type' => ['required', Rule::in(array_keys(EmployeeProfile::EMPLOYMENT_TYPES))],
            'hiring_manager_id' => ['nullable', 'integer', $choices->colleague()],
            'position_id' => ['nullable', 'integer', Rule::exists('hr_positions', 'id')],
        ]);

        try {
            $requisition = $this->requisitions->raise($input, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.hiring.index').'#raise')->with('hr_error', $denied->getMessage())->withInput();
        }

        return redirect()->route('hr.hiring.requisitions.show', $requisition)->with('hr_status', 'Saved as a draft. Send it for approval when it is ready.');
    }

    public function show(Request $request, HrRequisition $requisition): View
    {
        $user = $request->user();
        abort_unless($this->access->canSeeRequisition($user, $requisition), 403);

        $requisition->load(['department:id,name', 'company', 'grade', 'requester:id,name', 'hiringManager:id,name', 'managerApprover:id,name', 'decider:id,name', 'replaces:id,name']);
        $manages = $this->access->managesRequisition($user, $requisition);
        $seesCandidates = $this->access->canSeeCandidates($user, $requisition);
        $seesAll = $this->access->seesAllInterviews($user, $requisition);

        $applications = $seesCandidates
            ? $requisition->applications()
                ->with(['candidate:id,name,email,source,referred_by', 'candidate.referrer:id,name', 'interviews.evaluations'])
                ->when(! $seesAll, fn ($query) => $query->whereHas('interviews.evaluations', fn ($panel) => $panel->where('user_id', $user->id)))
                ->orderBy('id')
                ->get()
            : collect();

        return view('hr.hiring.requisition', [
            'requisition' => $requisition,
            'manages' => $manages,
            'canDecide' => $this->requisitions->canDecide($user, $requisition),
            'seesCandidates' => $seesCandidates,
            'seesAll' => $seesAll,
            'applications' => $applications,
            'budget' => $this->requisitions->budget($requisition),
            'advert' => $this->requisitions->advert($requisition),
            'hired' => $this->requisitions->hiredCount($requisition),
            'candidates' => $manages && $requisition->isOpen()
                ? $this->access->constrainCandidates(HrCandidate::query(), $user)->whereDoesntHave('applications', fn ($query) => $query->where('requisition_id', $requisition->id))->orderBy('name')->limit(500)->get(['id', 'name', 'email'])
                : collect(),
            'pipeline' => $this->pipeline,
        ]);
    }

    public function submit(Request $request, HrRequisition $requisition): RedirectResponse
    {
        abort_unless($this->access->canSeeRequisition($request->user(), $requisition), 403);

        try {
            $this->requisitions->submit($requisition, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->toShow($requisition)->with('hr_error', $denied->getMessage());
        }

        return $this->toShow($requisition)->with('hr_status', $requisition->approval_step === HrRequisition::STEP_MANAGER
            ? 'Sent to '.($requisition->managerApprover?->name ?? 'your manager').' for approval. HR approves it next.'
            : 'Sent to HR for approval.');
    }

    public function decide(Request $request, HrRequisition $requisition): RedirectResponse
    {
        abort_unless($this->access->canSeeRequisition($request->user(), $requisition), 403);

        $input = $request->validate([
            'action' => ['required', Rule::in(['approve', 'decline'])],
            'note' => ['nullable', 'string', 'max:300', 'required_if:action,decline'],
        ], ['note.required_if' => 'Say why the requisition is declined.']);

        try {
            $input['action'] === 'approve'
                ? $this->requisitions->approve($requisition, $input['note'] ?? null, $request->user())
                : $this->requisitions->decline($requisition, (string) $input['note'], $request->user());
        } catch (LeaveDenied $denied) {
            return $this->toShow($requisition)->with('hr_error', $denied->getMessage());
        }

        return $this->toShow($requisition)->with('hr_status', match (true) {
            $input['action'] === 'decline' => 'Declined. The person who raised it is told.',
            $requisition->status === HrRequisition::APPROVED => 'Approved. Candidates can now be added.',
            default => 'Approved. It now goes to HR.',
        });
    }

    public function close(Request $request, HrRequisition $requisition): RedirectResponse
    {
        abort_unless($this->access->canSeeRequisition($request->user(), $requisition), 403);

        $input = $request->validate(['reason' => ['required', Rule::in(array_keys(HrRequisition::CLOSE_REASONS))]]);

        try {
            $this->requisitions->close($requisition, $input['reason'], $request->user());
        } catch (LeaveDenied $denied) {
            return $this->toShow($requisition)->with('hr_error', $denied->getMessage());
        }

        return $this->toShow($requisition)->with('hr_status', 'The requisition is closed.');
    }

    public function criteria(Request $request, HrRequisition $requisition): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeRequisition($request->user(), $requisition);

        $input = $request->validate(['criteria' => ['nullable', 'string', 'max:2000']]);
        $this->requisitions->saveCriteria($requisition, (string) ($input['criteria'] ?? ''), $request->user());

        return redirect()->to(route('hr.hiring.requisitions.show', $requisition).'#criteria')->with('hr_status', 'Saved. New evaluations use these criteria.');
    }

    /** Group HR keeps the offer letter templates and the referral rules: they apply to the whole group. */
    public function settings(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->hrAccess->authorizeGroup($request->user());

        $input = $request->validate([
            'templates' => ['nullable', 'array', 'max:60'],
            'templates.*' => ['nullable', 'string', 'max:'.Offers::MAX_LETTER],
            'referral_rate' => ['required', 'numeric', 'between:0,100'],
            'clawback_months' => ['required', 'integer', 'between:0,60'],
        ]);

        $this->offers->saveTemplates((array) ($input['templates'] ?? []), $request->user());
        $this->referrals->saveRules((float) $input['referral_rate'], (int) $input['clawback_months'], $request->user());

        return redirect()->to(route('hr.hiring.index').'#settings')->with('hr_status', 'Saved the offer letter templates and the referral rules.');
    }

    /**
     * The requisitions a person follows on the Hiring page: those of the companies they do HR for or read (whole-group
     * HR sees all), and in any case those they raised, hire for or approve as the manager.
     *
     * @param  Builder<HrRequisition>  $query
     */
    private function reachableRequisitions(Builder $query, User $user, bool $byCompany): void
    {
        $scope = $this->hrAccess->visible($user);

        if ($byCompany && $scope->isAll()) {
            return;
        }

        $query->where(function ($reach) use ($user, $byCompany, $scope): void {
            $reach->where('requested_by', $user->id)
                ->orWhere('hiring_manager_id', $user->id)
                ->orWhere('manager_approver_id', $user->id);

            if ($byCompany && ! $scope->isEmpty()) {
                $reach->orWhereIn('company_id', $scope->companyIds);
            }
        });
    }

    private function toShow(HrRequisition $requisition): RedirectResponse
    {
        return redirect()->route('hr.hiring.requisitions.show', $requisition);
    }
}
