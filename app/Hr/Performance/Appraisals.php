<?php

namespace App\Hr\Performance;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Models\HrAppraisal;
use App\Models\HrAppraisalCycle;
use App\Models\User;
use App\Notifications\HrNotice;
use Illuminate\Support\Facades\DB;

/**
 * The appraisal itself: the person rates each goal and competency first, then the manager does. Ratings run 1 to 5 in
 * tenths, and a rating of 4.0 or more needs an evidence comment. When the manager sends their ratings the overall
 * rating is worked out and the appraisal enters calibration at its first level.
 */
final class Appraisals
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PerformanceAccess $access,
        private readonly HrAccess $hrAccess,
    ) {}

    /**
     * The person's own ratings. Saved as a draft, or sent when $submit is true; once sent they no longer change.
     *
     * @param  array{goals?: array<int|string, array{rating?: string|float|null, comment?: string|null}>, competencies?: array<int|string, array{rating?: string|float|null, comment?: string|null}>}  $input
     */
    public function rateSelf(HrAppraisal $appraisal, array $input, bool $submit, User $actor): void
    {
        if ($actor->id !== $appraisal->user_id) {
            throw new LeaveDenied('Only the person gives their own self rating.');
        }

        $this->assertPhase($appraisal, [HrAppraisalCycle::APPRAISAL]);

        if ($appraisal->goals_status !== HrAppraisal::GOALS_APPROVED) {
            throw new LeaveDenied('Your goals must be approved by your manager before you rate them.');
        }

        if ($appraisal->self_submitted_at !== null) {
            throw new LeaveDenied('You have already sent your self rating.');
        }

        $this->save($appraisal, $input, 'self', $submit);

        if ($submit) {
            $appraisal->update(['self_submitted_at' => now()]);
            $manager = $this->access->chain($appraisal->user)['manager'];
            $raters = $manager !== null ? collect([$manager]) : $this->hrAccess->hrPeople(about: $appraisal->user)->where('id', '!=', $actor->id);

            foreach ($raters as $rater) {
                $rater->notify(new HrNotice(HrNotice::APPRAISAL_STEP, $actor->name.' has rated themselves', 'Give your ratings on their appraisal.', route('hr.performance.show', $appraisal)));
            }
        }

        $this->audit->record($submit ? 'hr_self_rating_submitted' : 'hr_self_rating_saved', $actor, 'hr_appraisal', $appraisal->id);
    }

    /**
     * The manager's ratings, after the person's. Sending them works out the overall rating and starts calibration.
     *
     * @param  array{goals?: array<int|string, array{rating?: string|float|null, comment?: string|null}>, competencies?: array<int|string, array{rating?: string|float|null, comment?: string|null}>}  $input
     */
    public function rateAsManager(HrAppraisal $appraisal, array $input, bool $submit, User $actor): void
    {
        $person = $appraisal->user;

        if (! $this->access->canRateAsManager($actor, $person)) {
            throw new LeaveDenied($actor->id === $person->id ? 'You cannot give the manager\'s rating on your own appraisal.' : 'Only the person\'s manager gives the manager\'s rating.');
        }

        $this->assertPhase($appraisal, [HrAppraisalCycle::APPRAISAL, HrAppraisalCycle::CALIBRATION]);

        if ($appraisal->self_submitted_at === null) {
            throw new LeaveDenied('The person rates themselves first. Their self rating has not been sent yet.');
        }

        if ($appraisal->manager_submitted_at !== null) {
            throw new LeaveDenied('The manager\'s rating has already been sent. Changes now go through calibration.');
        }

        DB::transaction(function () use ($appraisal, $input, $submit, $actor, $person): void {
            $this->save($appraisal, $input, 'manager', $submit);

            if (! $submit) {
                return;
            }

            $overall = $this->overall($appraisal);
            $levels = array_keys($this->access->levels($person));

            $appraisal->update([
                'manager_submitted_at' => now(),
                'manager_rated_by' => $actor->id,
                'overall_rating' => $overall,
                'calibrated_rating' => $overall,
                'calibration_level' => $levels[0],
            ]);
        });

        $this->audit->record($submit ? 'hr_manager_rating_submitted' : 'hr_manager_rating_saved', $actor, 'hr_appraisal', $appraisal->id, null, $submit ? ['overall_rating' => $appraisal->overall_rating] : null);
    }

    /** The overall rating from the manager's ratings and the cycle's weights. */
    public function overall(HrAppraisal $appraisal): ?float
    {
        $cycle = $appraisal->cycle;
        $goals = $appraisal->goals()->get()
            ->filter(fn ($goal): bool => $goal->manager_rating !== null)
            ->map(fn ($goal): array => ['rating' => $goal->manager_rating, 'weight' => $goal->weight])
            ->values()->all();
        $competencies = $appraisal->competencies()->whereNotNull('manager_rating')->pluck('manager_rating')->map(fn ($rating): float => (float) $rating)->all();

        return Scoring::overall($goals, $competencies, $cycle->goal_weight, $cycle->competency_weight);
    }

    /**
     * Checks and saves one side's ratings. Every rating must be on the scale, and any of 4.0 or more needs evidence.
     * When sending, every goal and competency must be rated.
     *
     * @param  array{goals?: array<int|string, array{rating?: string|float|null, comment?: string|null}>, competencies?: array<int|string, array{rating?: string|float|null, comment?: string|null}>}  $input
     * @param  'self'|'manager'  $side
     */
    private function save(HrAppraisal $appraisal, array $input, string $side, bool $submit): void
    {
        $lines = [
            'goals' => $appraisal->goals()->get(),
            'competencies' => $appraisal->competencies()->get(),
        ];
        $updates = [];

        foreach ($lines as $group => $models) {
            foreach ($models as $model) {
                $given = $input[$group][$model->id] ?? [];
                $rating = trim((string) ($given['rating'] ?? ''));
                $comment = trim((string) ($given['comment'] ?? ''));
                $label = $group === 'goals' ? 'goal "'.$model->title.'"' : $model->name;

                if ($rating === '') {
                    if ($submit) {
                        throw new LeaveDenied('Rate every goal and competency before sending. '.ucfirst($label).' has no rating.');
                    }

                    $updates[] = [$model, null, $comment === '' ? null : $comment];

                    continue;
                }

                if (! Scoring::valid($rating)) {
                    throw new LeaveDenied('Ratings run from 1 to 5, with at most one decimal. Check '.$label.'.');
                }

                $value = Scoring::roundHalfUp($rating, 1);

                if ($value >= Scoring::EVIDENCE_FROM && $comment === '') {
                    throw new LeaveDenied('A rating of '.number_format(Scoring::EVIDENCE_FROM, 1).' or more needs evidence. Add a comment on '.$label.'.');
                }

                $updates[] = [$model, $value, $comment === '' ? null : mb_substr($comment, 0, 2000)];
            }
        }

        foreach ($updates as [$model, $value, $comment]) {
            $model->update([$side.'_rating' => $value, $side.'_comment' => $comment]);
        }
    }

    /**
     * @param  list<string>  $phases
     */
    private function assertPhase(HrAppraisal $appraisal, array $phases): void
    {
        if ($appraisal->calibration_level === PerformanceAccess::CLOSED_WITHOUT_RATING) {
            throw new LeaveDenied('HR closed this appraisal without a rating.');
        }

        if (! in_array($appraisal->cycle->status, $phases, true)) {
            throw new LeaveDenied('Ratings are given in the appraisal phase. This cycle is in the '.lcfirst($appraisal->cycle->phaseLabel()).' phase.');
        }
    }
}
