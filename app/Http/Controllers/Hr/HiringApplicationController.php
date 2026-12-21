<?php

namespace App\Http\Controllers\Hr;

use App\Documents\InvalidDocument;
use App\Hr\Access\PersonChoices;
use App\Hr\Hiring\HiringAccess;
use App\Hr\Hiring\Offers;
use App\Hr\Hiring\Onboarding;
use App\Hr\Hiring\Pipeline;
use App\Hr\Hiring\Referrals;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Payroll\PayAccess;
use App\Http\Controllers\Controller;
use App\Models\HrApplication;
use App\Models\HrCandidate;
use App\Models\HrGrade;
use App\Models\HrInterview;
use App\Models\HrInterviewEvaluation;
use App\Models\HrOffer;
use App\Models\HrRequisition;
use App\Models\User;
use App\Team\Departments;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Candidates, their applications, the stage they are at, interviews and evaluations. */
class HiringApplicationController extends Controller
{
    public function __construct(
        private readonly HiringAccess $access,
        private readonly Pipeline $pipeline,
        private readonly Offers $offers,
        private readonly Onboarding $onboarding,
        private readonly Referrals $referrals,
        private readonly HrAccess $hrAccess,
    ) {}

    /** HR records a candidate, with their CV, and may put them forward for a requisition at once. */
    public function candidate(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'email' => ['required', 'string', 'email', 'max:191'],
            'phone' => ['nullable', 'string', 'max:40'],
            'source' => ['required', Rule::in(array_keys(HrCandidate::SOURCES))],
            'referred_by' => ['nullable', 'integer', 'required_if:source,referral', Rule::exists('users', 'id')->where('is_active', true)],
            'requisition_id' => ['nullable', 'integer', Rule::exists('hr_requisitions', 'id')],
            'cv' => ['nullable', 'file', 'mimes:pdf,doc,docx', 'max:'.(int) ceil(config('hr.documents.max_bytes') / 1024)],
        ], ['referred_by.required_if' => 'Choose the colleague who referred the candidate.']);
        $requisition = empty($input['requisition_id']) ? null : HrRequisition::query()->findOrFail($input['requisition_id']);

        if ($requisition !== null) {
            $this->access->authorizeRequisition($request->user(), $requisition);
        }

        try {
            $candidate = $this->pipeline->addCandidate($input, $request->file('cv'), $request->user());

            if ($requisition !== null) {
                $application = $this->pipeline->apply($candidate, $requisition, $request->user());

                return redirect()->route('hr.hiring.applications.show', $application)->with('hr_status', $candidate->name.' is added as a candidate.');
            }
        } catch (LeaveDenied|InvalidDocument $denied) {
            return redirect()->to(route('hr.hiring.index').'#candidates')->with('hr_error', $denied->getMessage())->withInput();
        }

        return redirect()->to(route('hr.hiring.index').'#candidates')->with('hr_status', $candidate->name.' is added as a candidate.');
    }

    public function cv(Request $request, HrCandidate $candidate): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeCandidate($request->user(), $candidate);

        $request->validate(['cv' => ['required', 'file', 'mimes:pdf,doc,docx', 'max:'.(int) ceil(config('hr.documents.max_bytes') / 1024)]]);

        try {
            $this->pipeline->attachCv($candidate, $request->file('cv'), $request->user());
        } catch (LeaveDenied|InvalidDocument $denied) {
            return back()->with('hr_error', $denied->getMessage());
        }

        return back()->with('hr_status', 'The CV is added.');
    }

    /** HR puts an existing candidate forward for a requisition. */
    public function store(Request $request, HrRequisition $requisition): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeRequisition($request->user(), $requisition);

        $input = $request->validate(['candidate_id' => ['required', 'integer', Rule::exists('hr_candidates', 'id')]]);

        try {
            $application = $this->pipeline->apply(HrCandidate::query()->findOrFail($input['candidate_id']), $requisition, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.hiring.requisitions.show', $requisition).'#candidates')->with('hr_error', $denied->getMessage());
        }

        return redirect()->route('hr.hiring.applications.show', $application)->with('hr_status', 'Added to the requisition.');
    }

    public function show(Request $request, HrApplication $application, PayAccess $payAccess): View
    {
        $user = $request->user();
        $application->load(['requisition.hiringManager:id,name', 'requisition.company', 'requisition.grade', 'requisition.department:id,name']);
        abort_unless($this->access->canSeeApplication($user, $application), 403);

        $manages = $this->access->managesRequisition($user, $application->requisition);
        $seesAll = $this->access->seesAllInterviews($user, $application->requisition);
        $application->load([
            'candidate.referrer:id,name',
            'candidate.cvs',
            'stages.changer:id,name',
            'interviews.evaluations.user:id,name',
            'hiredUser:id,name',
            'referralReward.referrer:id,name',
        ]);

        $interviews = $seesAll
            ? $application->interviews
            : $application->interviews->filter(fn (HrInterview $interview): bool => $this->access->isOnInterview($user, $interview))->values();

        $offers = $manages ? $application->offers()->with(['company', 'grade', 'preparer:id,name', 'approver:id,name'])->get() : collect();
        $offers->each(fn (HrOffer $offer) => $offer->setRelation('application', $application));
        $offerPay = $offers->mapWithKeys(fn (HrOffer $offer): array => [$offer->id => $this->onboarding->seesOfferPay($user, $offer)]);
        $referrer = $application->candidate->referrer;

        $checks = $offers->mapWithKeys(fn (HrOffer $offer): array => [$offer->id => $this->offers->rangeCheck($offer)]);
        $existingAccount = $manages ? $this->onboarding->existingAccount($application) : null;
        $hireFromElsewhere = $existingAccount !== null && $this->onboarding->isHireFromElsewhere($user, $existingAccount);
        $existingElsewhere = $existingAccount !== null && ! $hireFromElsewhere && ! $this->hrAccess->managesPerson($user, $existingAccount);
        $existingAccount = $existingElsewhere ? null : $existingAccount;

        return view('hr.hiring.application', [
            'application' => $application,
            'candidate' => $application->candidate,
            'requisition' => $application->requisition,
            'manages' => $manages,
            'seesAll' => $seesAll,
            'canOpenCv' => $this->access->canOpenCv($user, $application->candidate),
            'interviews' => $interviews,
            'average' => $seesAll ? $this->pipeline->averageScore($application->interviews) : null,
            'offers' => $offers,
            'offerChecks' => $checks,
            'offerPay' => $offerPay,
            'seesNewOfferPay' => $manages && $payAccess->coversCompany($user, $application->requisition->company_id),
            'existingElsewhere' => $existingElsewhere,
            'hireFromElsewhere' => $hireFromElsewhere,
            'drafts' => $offers->where('status', HrOffer::APPROVED)->filter(fn (HrOffer $offer): bool => $offerPay[$offer->id])->mapWithKeys(fn (HrOffer $offer): array => [$offer->id => $this->offers->draftLetter($offer)]),
            'offerDefaults' => $manages ? $this->offers->defaults($application) : null,
            'acceptedOffer' => $manages ? $this->onboarding->acceptedOffer($application) : null,
            'existingAccount' => $existingAccount,
            'existingIsEmployee' => $existingAccount !== null && $this->onboarding->isEmployee($existingAccount),
            'offerMayApprove' => $offers->mapWithKeys(fn (HrOffer $offer): array => [$offer->id => $offer->prepared_by !== $user->id || ! Offers::needsSecondPerson($checks[$offer->id]['status'])]),
            'roles' => $manages ? $this->onboarding->assignableRoles($user) : [],
            'referrerExcluded' => $referrer !== null && $this->referrals->isExcluded($referrer, $application->requisition),
            'staff' => $manages ? $this->interviewerChoices($user, $application->requisition) : collect(),
            'companies' => $manages ? $payAccess->companies($user)->where('is_active', true)->values() : collect(),
            'grades' => $manages ? HrGrade::query()->where('is_active', true)->orderBy('sort_order')->orderBy('code')->get(['id', 'code', 'name', 'notice_months']) : collect(),
        ]);
    }

    public function stage(Request $request, HrApplication $application): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeRequisition($request->user(), $application->requisition()->firstOrFail());

        $input = $request->validate([
            'stage' => ['required', Rule::in(array_keys(HrApplication::STAGES))],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        try {
            $this->pipeline->moveStage($application, $input['stage'], $input['note'] ?? null, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->toShow($application, 'stage')->with('hr_error', $denied->getMessage());
        }

        return $this->toShow($application, 'stage')->with('hr_status', 'Moved to '.lcfirst($application->stageLabel()).'.');
    }

    public function schedule(Request $request, HrApplication $application, PersonChoices $choices): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeRequisition($request->user(), $application->requisition()->firstOrFail());

        $input = $request->validate([
            'scheduled_at' => ['required', 'date'],
            'mode' => ['required', Rule::in(array_keys(HrInterview::MODES))],
            'location' => ['nullable', 'string', 'max:200'],
            'interviewers' => ['required', 'array', 'min:1', 'max:'.Pipeline::MAX_INTERVIEWERS],
            'interviewers.*' => ['integer', $choices->colleague()],
        ], ['interviewers.required' => 'Choose at least one interviewer.']);

        try {
            $this->pipeline->schedule($application, $input, array_map('intval', $input['interviewers']), $request->user());
        } catch (LeaveDenied $denied) {
            return $this->toShow($application, 'interviews')->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->toShow($application, 'interviews')->with('hr_status', 'The interview is scheduled and each interviewer is told in the bell.');
    }

    public function evaluate(Request $request, HrInterview $interview): RedirectResponse
    {
        $input = $request->validate([
            'ratings' => ['required', 'array'],
            'ratings.*' => ['required', 'integer', 'between:1,5'],
            'recommendation' => ['required', Rule::in(array_keys(HrInterviewEvaluation::RECOMMENDATIONS))],
            'comments' => ['nullable', 'string', 'max:3000'],
        ]);

        $interview->load('application.requisition');
        abort_unless($interview->evaluations()->where('user_id', $request->user()->id)->exists(), 403);

        try {
            $this->pipeline->evaluate($interview, $input['ratings'], $input['recommendation'], $input['comments'] ?? null, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->toShow($interview->application, 'interviews')->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->toShow($interview->application, 'interviews')->with('hr_status', 'Your evaluation is saved.');
    }

    /**
     * Who may be put on an interview panel: the staff of the companies the HR person looks after, and the
     * requisition's hiring manager and requester wherever they work.
     *
     * @return Collection<int, User>
     */
    private function interviewerChoices(User $actor, HrRequisition $requisition): Collection
    {
        $people = Departments::staff(User::query());
        $scope = $this->hrAccess->managed($actor);

        if (! $scope->isAll()) {
            $people->where(fn ($reach) => $reach
                ->whereIn('id', array_filter([$requisition->hiring_manager_id, $requisition->requested_by]))
                ->orWhere(fn ($inScope) => $scope->constrainUsers($inScope, 'id')));
        }

        return $people->orderBy('name')->get(['id', 'name']);
    }

    private function toShow(HrApplication $application, string $anchor): RedirectResponse
    {
        return redirect()->to(route('hr.hiring.applications.show', $application).'#'.$anchor);
    }
}
