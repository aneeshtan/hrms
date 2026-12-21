<?php

namespace App\Hr\Performance;

use App\Audit\AuditLogger;
use App\Hr\LeaveDenied;
use App\Hr\Org\Pay;
use App\Models\HrAppraisal;
use App\Models\HrPip;
use App\Models\User;
use App\Notifications\HrNotice;
use Illuminate\Support\Collection;

/**
 * Improvement plans. A rating of 2.0 or below is flagged for consideration; the head of department or HR decides
 * whether a plan starts. A plan is seen only by the person's HR, the person, and the person's manager and second-level manager,
 * and every look at it by someone other than the person is written to the audit log.
 */
final class ImprovementPlans
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PerformanceAccess $access,
    ) {}

    public function flagged(HrAppraisal $appraisal): bool
    {
        $rating = $appraisal->currentRating();

        return $rating !== null && Scoring::tenths($rating) <= Scoring::tenths(Scoring::PIP_AT_OR_BELOW);
    }

    /**
     * Appraisals flagged and still waiting for a decision, from those given.
     *
     * @param  Collection<int, HrAppraisal>  $appraisals
     * @return Collection<int, HrAppraisal>
     */
    public function awaitingDecision(Collection $appraisals): Collection
    {
        return $appraisals->filter(fn (HrAppraisal $appraisal): bool => $appraisal->pip_decision === null && $this->flagged($appraisal))->values();
    }

    /** The person's HR, or the head of the person's department, decides. Never the person. */
    public function canDecide(User $actor, HrAppraisal $appraisal): bool
    {
        if ($actor->id === $appraisal->user_id) {
            return false;
        }

        return $this->access->managesPerson($actor, $appraisal->user) || $this->access->chain($appraisal->user)['hod']?->id === $actor->id;
    }

    /**
     * Records the decision. When a plan starts, its objectives, support and review dates are saved with it.
     *
     * @param  array{decision: string, objectives?: string|null, support?: string|null, review_dates?: list<string>|null}  $input
     */
    public function decide(HrAppraisal $appraisal, array $input, User $actor): ?HrPip
    {
        if (! $this->canDecide($actor, $appraisal)) {
            throw new LeaveDenied('Only HR or the head of the person\'s department decides on an improvement plan.');
        }

        if (! $this->flagged($appraisal)) {
            throw new LeaveDenied('Only a rating of '.number_format(Scoring::PIP_AT_OR_BELOW, 1).' or below is considered for an improvement plan.');
        }

        if ($appraisal->pip_decision !== null) {
            throw new LeaveDenied('An improvement plan was already decided for this appraisal.');
        }

        $pip = null;

        if ($input['decision'] === 'pip') {
            $objectives = trim((string) ($input['objectives'] ?? ''));

            if ($objectives === '') {
                throw new LeaveDenied('Write the objectives of the improvement plan.');
            }

            $pip = HrPip::query()->create([
                'appraisal_id' => $appraisal->id,
                'user_id' => $appraisal->user_id,
                'objectives' => $objectives,
                'support' => trim((string) ($input['support'] ?? '')) ?: null,
                'review_dates' => array_values(array_filter($input['review_dates'] ?? [])),
                'outcome' => 'open',
                'created_by' => $actor->id,
            ]);
        }

        $appraisal->update(['pip_decision' => $input['decision'] === 'pip' ? 'pip' : 'no_pip', 'pip_decided_by' => $actor->id]);
        $this->audit->record('hr_pip_decided', $actor, 'hr_appraisal', $appraisal->id, null, ['decision' => $appraisal->pip_decision, 'pip_id' => $pip?->id]);

        if ($pip !== null) {
            $appraisal->user->notify(new HrNotice(HrNotice::PIP_STARTED, 'An improvement plan has been set for you', 'Read its objectives and review dates, and talk to your manager about the support you need.', route('hr.performance.pips.show', $pip)));
        }

        return $pip;
    }

    /** The person's HR, the person, and the person's manager and second-level manager. */
    public function canSee(User $actor, HrPip $pip): bool
    {
        return $actor->id === $pip->user_id || $this->access->managesPerson($actor, $pip->user) || $this->access->inManagerChain($actor, $pip->user);
    }

    /** HR or the person's manager chain update a plan's outcome. Never the person. */
    public function canUpdate(User $actor, HrPip $pip): bool
    {
        return $actor->id !== $pip->user_id && ($this->access->managesPerson($actor, $pip->user) || $this->access->inManagerChain($actor, $pip->user));
    }

    /** Writes a look at a plan to the audit log, unless it is the person's own. */
    public function noteViewed(User $actor, HrPip $pip): void
    {
        if ($actor->id !== $pip->user_id) {
            $this->audit->record(Pay::VIEWED, $actor, 'hr_pip', $pip->id, null, null, ['shown' => ['improvement_plan'], 'user_id' => $pip->user_id]);
        }
    }

    /**
     * @param  array{outcome: string, outcome_note?: string|null, review_dates?: list<string>|null, support?: string|null}  $input
     */
    public function update(HrPip $pip, array $input, User $actor): void
    {
        if (! $this->canUpdate($actor, $pip)) {
            throw new LeaveDenied('Only HR or the person\'s manager updates an improvement plan.');
        }

        $before = ['outcome' => $pip->outcome];
        $pip->update([
            'outcome' => $input['outcome'],
            'outcome_note' => trim((string) ($input['outcome_note'] ?? '')) ?: null,
            'support' => trim((string) ($input['support'] ?? '')) ?: $pip->support,
            'review_dates' => array_values(array_filter($input['review_dates'] ?? [])) ?: $pip->review_dates,
        ]);

        $this->audit->record('hr_pip_updated', $actor, 'hr_pip', $pip->id, $before, ['outcome' => $pip->outcome]);
    }
}
