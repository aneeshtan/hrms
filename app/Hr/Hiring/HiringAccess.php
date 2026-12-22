<?php

namespace App\Hr\Hiring;

use App\Hr\HrAccess;
use App\Models\EmployeeProfile;
use App\Models\HrApplication;
use App\Models\HrCandidate;
use App\Models\HrInterview;
use App\Models\HrInterviewEvaluation;
use App\Models\HrOffer;
use App\Models\HrRequisition;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;

/**
 * Who sees what in Hiring. HR sees and does everything for the requisitions of the companies they look after (a
 * requisition with no company is the whole group's). A manager raises requisitions and follows the ones they raised
 * or hire for, and approves those of their direct reports. Candidates' details are seen by the requisition's HR, its
 * hiring manager and the interviewers on it; an interviewer sees only the interviews they are on and their own
 * evaluation. A candidate in the talent pool (on no requisition) is seen by group HR and the HR person who added them.
 * A country or general manager with a viewer grant reads the requisitions and headcount of their companies, never a
 * candidate.
 */
final class HiringAccess
{
    public function __construct(private readonly HrAccess $access) {}

    /** Does HR work for somebody. Use managesRequisition or managesCandidate before acting. */
    public function manages(User $user): bool
    {
        return $this->access->manages($user);
    }

    /** Does HR for the whole group: offer letter templates and referral rules. */
    public function managesGroup(User $user): bool
    {
        return $this->access->managesGroup($user);
    }

    /** Reads requisitions through a viewer grant without doing HR work. */
    public function isViewer(User $user): bool
    {
        return $this->access->isViewer($user);
    }

    /** Does HR for the requisition's company. */
    public function managesRequisition(User $user, HrRequisition $requisition): bool
    {
        return $this->access->managesCompany($user, $requisition->company_id);
    }

    /** Does HR for the company an offer is made in (the requisition's when the offer names none). */
    public function managesOffer(User $user, HrOffer $offer): bool
    {
        $companyId = $offer->company_id ?? $offer->application?->requisition?->company_id;

        return $this->access->managesCompany($user, $companyId)
            && ($offer->application?->requisition === null || $this->managesRequisition($user, $offer->application->requisition));
    }

    /**
     * Does HR for a candidate: group HR, the HR person who added them, or HR of a company one of their applications is
     * for.
     */
    public function managesCandidate(User $user, HrCandidate $candidate): bool
    {
        if ($this->access->managesGroup($user)) {
            return true;
        }

        if (! $this->manages($user)) {
            return false;
        }

        return $candidate->created_by === $user->id
            || $this->constrainCandidates(HrCandidate::query()->whereKey($candidate->id), $user)->exists();
    }

    /** @throws AuthorizationException */
    public function authorizeRequisition(User $user, HrRequisition $requisition): void
    {
        $this->access->authorizeCompany($user, $requisition->company_id);
    }

    /** @throws AuthorizationException */
    public function authorizeCandidate(User $user, HrCandidate $candidate): void
    {
        $this->managesCandidate($user, $candidate) || throw new AuthorizationException('That candidate is outside the hiring you look after.');
    }

    /** @throws AuthorizationException */
    public function authorizeOffer(User $user, HrOffer $offer): void
    {
        $this->managesOffer($user, $offer) || throw new AuthorizationException('That offer is outside the hiring you look after.');
    }

    /**
     * The people who left that this person may name as the one a requisition replaces: for HR, the leavers they look
     * after; for anyone else, only their own former direct reports.
     *
     * @return EloquentBuilder<User>
     */
    public function replaceable(User $user): EloquentBuilder
    {
        $leavers = User::query()->whereIn('id', EmployeeProfile::query()->whereNotNull('left_on')->select('user_id'));

        return $this->manages($user)
            ? $this->access->managed($user)->constrainUsers($leavers, 'id')
            : $leavers->where('reports_to_id', $user->id);
    }

    /** Whether anyone with an active account reports to this person. */
    public function hasTeam(User $user): bool
    {
        return User::query()->where('reports_to_id', $user->id)->where('is_active', true)->exists();
    }

    /** Whether this person is on any interview panel. */
    public function isInterviewer(User $user): bool
    {
        return HrInterviewEvaluation::query()->where('user_id', $user->id)->exists();
    }

    /** May open the Hiring page: HR, viewers, managers, and anyone on an interview panel. */
    public function canOpen(User $user): bool
    {
        return $this->manages($user) || $this->isViewer($user) || $this->hasTeam($user) || $this->isInterviewer($user) || $this->isHiringManager($user);
    }

    /** May raise a requisition: HR and anyone people report to. */
    public function canRaise(User $user): bool
    {
        return $this->manages($user) || $this->hasTeam($user);
    }

    public function canSeeRequisition(User $user, HrRequisition $requisition): bool
    {
        return $this->managesRequisition($user, $requisition)
            || $this->access->visible($user)->coversCompany($requisition->company_id)
            || in_array($user->id, [$requisition->requested_by, $requisition->hiring_manager_id, $requisition->manager_approver_id], true)
            || $this->interviewsOn($user, $requisition);
    }

    /** May see the candidates of a requisition and their details: its HR, its hiring manager and its interviewers. */
    public function canSeeCandidates(User $user, HrRequisition $requisition): bool
    {
        return $this->managesRequisition($user, $requisition) || $requisition->hiring_manager_id === $user->id || $this->interviewsOn($user, $requisition);
    }

    /** Sees every interview and evaluation of a requisition, not only their own: its HR and the hiring manager. */
    public function seesAllInterviews(User $user, HrRequisition $requisition): bool
    {
        return $this->managesRequisition($user, $requisition) || $requisition->hiring_manager_id === $user->id;
    }

    public function isOnInterview(User $user, HrInterview $interview): bool
    {
        return $interview->evaluations->contains('user_id', $user->id);
    }

    /** May open a candidate's CV: their HR, or the hiring manager of one of their applications. */
    public function canOpenCv(User $user, HrCandidate $candidate): bool
    {
        return $this->managesCandidate($user, $candidate)
            || $candidate->applications()->whereHas('requisition', fn ($query) => $query->where('hiring_manager_id', $user->id))->exists();
    }

    /** May open an application: its HR, the requisition's hiring manager, and the interviewers on one of its interviews. */
    public function canSeeApplication(User $user, HrApplication $application): bool
    {
        $requisition = $application->requisition;

        return $requisition !== null && ($this->seesAllInterviews($user, $requisition)
            || HrInterviewEvaluation::query()->where('user_id', $user->id)->whereHas('interview', fn ($query) => $query->where('application_id', $application->id))->exists());
    }

    /**
     * Narrows a query of requisitions to those whose company the person does HR for (or reads, when $visible).
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $requisitions
     * @return TBuilder
     */
    public function constrainRequisitions(Builder $requisitions, User $user, bool $visible = false, string $column = 'company_id'): Builder
    {
        return ($visible ? $this->access->visible($user) : $this->access->managed($user))->constrainByCompany($requisitions, $column);
    }

    /**
     * Narrows a query of candidates to those the person does HR for: everyone for group HR; otherwise those they added
     * and those with an application to a requisition of a company they look after.
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $candidates
     * @return TBuilder
     */
    public function constrainCandidates(Builder $candidates, User $user): Builder
    {
        $scope = $this->access->managed($user);

        if ($scope->isAll()) {
            return $candidates;
        }

        if ($scope->isEmpty()) {
            return $candidates->whereRaw('1 = 0');
        }

        return $candidates->where(fn ($reach) => $reach
            ->where('hr_candidates.created_by', $user->id)
            ->orWhereIn('hr_candidates.id', fn ($applied) => $applied->select('hr_applications.candidate_id')->from('hr_applications')
                ->join('hr_requisitions', 'hr_requisitions.id', '=', 'hr_applications.requisition_id')
                ->whereIn('hr_requisitions.company_id', $scope->companyIds)));
    }

    private function isHiringManager(User $user): bool
    {
        return HrRequisition::query()->where(fn ($query) => $query->where('hiring_manager_id', $user->id)->orWhere('requested_by', $user->id))->exists();
    }

    private function interviewsOn(User $user, HrRequisition $requisition): bool
    {
        return HrInterviewEvaluation::query()
            ->where('user_id', $user->id)
            ->whereHas('interview.application', fn ($query) => $query->where('requisition_id', $requisition->id))
            ->exists();
    }
}
