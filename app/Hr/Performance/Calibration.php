<?php

namespace App\Hr\Performance;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Models\Department;
use App\Models\HrAppraisal;
use App\Models\HrAppraisalCycle;
use App\Models\User;
use App\Notifications\HrNotice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Calibration: the overall rating passes from the manager to the second-level manager, the head of department and
 * finally HR (Total Rewards). Each level confirms the rating or changes it with a reason; every step is kept. HR's
 * step is the calibration confirmation that a rating above 4.0 needs before the cycle can close. The manager sets the
 * person's potential, which places them on the 9-box with their rating.
 */
final class Calibration
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PerformanceAccess $access,
        private readonly HrAccess $hrAccess,
    ) {}

    /**
     * Confirms or changes the overall rating at the appraisal's current level and passes it to the next one.
     *
     * @param  array{rating?: string|float|null, reason?: string|null, potential?: string|null}  $input
     */
    public function step(HrAppraisal $appraisal, array $input, User $actor): void
    {
        if ($actor->id === $appraisal->user_id) {
            throw new LeaveDenied('Nobody calibrates their own rating.');
        }

        if ($appraisal->cycle->status !== HrAppraisalCycle::CALIBRATION) {
            throw new LeaveDenied('Ratings are calibrated in the calibration phase.');
        }

        if ($appraisal->calibration_level === PerformanceAccess::CLOSED_WITHOUT_RATING) {
            throw new LeaveDenied('This appraisal was closed without a rating.');
        }

        if ($appraisal->calibration_level === null || $appraisal->calibration_level === 'done') {
            throw new LeaveDenied($appraisal->manager_submitted_at === null ? 'The manager has not sent their rating yet.' : 'Calibration of this rating is finished.');
        }

        $refusal = $this->access->calibrationRefusal($actor, $appraisal);

        if ($refusal !== null) {
            throw new LeaveDenied($refusal);
        }

        $substitute = $this->access->substitutesAt($actor, $appraisal);

        $before = $appraisal->calibrated_rating;
        $rating = trim((string) ($input['rating'] ?? ''));
        $after = $rating === '' ? $before : $rating;
        $reason = trim((string) ($input['reason'] ?? ''));

        if (! Scoring::valid($after)) {
            throw new LeaveDenied('Ratings run from 1 to 5, with at most one decimal.');
        }

        $after = Scoring::roundHalfUp($after, 1);

        if ($before !== null && Scoring::tenths($after) !== Scoring::tenths($before) && $reason === '') {
            throw new LeaveDenied('Give a reason for changing the rating from '.number_format($before, 1).' to '.number_format($after, 1).'.');
        }

        $potential = ($input['potential'] ?? null) ?: null;

        if ($potential !== null && ! array_key_exists($potential, HrAppraisal::POTENTIALS)) {
            throw new LeaveDenied('Choose low, medium or high potential.');
        }

        if ($potential === null && $appraisal->potential === null && $appraisal->calibration_level === 'rm') {
            throw new LeaveDenied('Set the person\'s potential: low, medium or high.');
        }

        $level = $appraisal->calibration_level;
        $next = $this->nextLevel($appraisal->user, $level);

        if ($substitute) {
            $reason = trim('HR acted in place of the '.lcfirst(PerformanceAccess::LEVELS[$level]).', as that level has nobody in it now. '.$reason);
        }

        DB::transaction(function () use ($appraisal, $level, $actor, $before, $after, $potential, $reason, $next): void {
            $appraisal->calibrationSteps()->create([
                'level' => $level,
                'actor_id' => $actor->id,
                'rating_before' => $before,
                'rating_after' => $after,
                'potential' => $potential,
                'reason' => $reason === '' ? null : mb_substr($reason, 0, 1000),
            ]);

            $appraisal->update([
                'calibrated_rating' => $after,
                'calibration_level' => $next,
                'potential' => $potential ?? $appraisal->potential,
                ...($level === 'hr' ? ['hr_confirmed_at' => now(), 'hr_confirmed_by' => $actor->id] : []),
            ]);
        });

        $this->audit->record('hr_rating_calibrated', $actor, 'hr_appraisal', $appraisal->id, ['rating' => $before], ['rating' => $after], ['level' => $level, 'potential' => $potential, 'in_place_of_level' => $substitute]);
        $this->tellNext($appraisal, $next, $actor);
    }

    /**
     * The appraisals in a cycle (or several) the actor may calibrate now: those at a level they hold, and for HR those
     * at HR's level (or at a level with nobody in it) of people they look after and took no earlier part in. Only the
     * appraisals the actor could hold are read, and their chains are worked out together, so the number of queries
     * does not grow with the number of appraisals.
     *
     * @param  HrAppraisalCycle|Collection<int, HrAppraisalCycle>  $cycles
     * @return Collection<int, HrAppraisal>
     */
    public function waitingFor(User $actor, HrAppraisalCycle|Collection $cycles): Collection
    {
        $cycleIds = $cycles instanceof HrAppraisalCycle ? [$cycles->id] : $cycles->pluck('id')->all();

        if ($cycleIds === []) {
            return collect();
        }

        $scope = $this->hrAccess->managed($actor);
        $headOf = Department::query()->where('head_user_id', $actor->id)->pluck('id')->all();

        $appraisals = HrAppraisal::query()
            ->whereIn('cycle_id', $cycleIds)
            ->with(['user.employeeProfile', 'calibrationSteps'])
            ->whereIn('calibration_level', array_keys(PerformanceAccess::LEVELS))
            ->where('user_id', '!=', $actor->id)
            ->when(! $scope->isAll(), fn ($inReach) => $inReach->whereIn('user_id', function ($people) use ($actor, $scope, $headOf): void {
                $people->select('id')->from('users')->where(function ($reach) use ($actor, $scope, $headOf): void {
                    $reach->where('reports_to_id', $actor->id)
                        ->orWhereIn('reports_to_id', fn ($reports) => $reports->select('id')->from('users')->where('reports_to_id', $actor->id))
                        ->when($headOf !== [], fn ($heads) => $heads->orWhereIn('department_id', $headOf))
                        ->when(! $scope->isEmpty(), fn ($hr) => $hr->orWhere(fn ($covered) => $scope->constrainUsers($covered, 'users.id')));
                });
            }))
            ->get();

        $this->access->preloadChains($appraisals->pluck('user'));

        return $appraisals
            ->filter(fn (HrAppraisal $appraisal): bool => $this->access->canCalibrate($actor, $appraisal))
            ->sortBy('user.name')
            ->values();
    }

    /**
     * Places appraisals on the 9-box: potential (high at the top) by performance (low on the left).
     *
     * @param  Collection<int, HrAppraisal>  $appraisals  With `user` loaded.
     * @return array{cells: array<string, array<string, list<string>>>, unplaced: int}
     */
    public function nineBox(Collection $appraisals): array
    {
        $cells = [];

        foreach (['high', 'medium', 'low'] as $potential) {
            foreach (['low', 'mid', 'high'] as $performance) {
                $cells[$potential][$performance] = [];
            }
        }

        $unplaced = 0;

        foreach ($appraisals as $appraisal) {
            $rating = $appraisal->currentRating();

            if ($rating === null || $appraisal->potential === null) {
                $unplaced++;

                continue;
            }

            $cells[$appraisal->potential][Scoring::performanceBand($rating)][] = $appraisal->user->name;
        }

        return ['cells' => $cells, 'unplaced' => $unplaced];
    }

    /**
     * The 9-box as counts for a large set of appraisals, worked out in the database: one row per potential and
     * rating, whatever the number of people. Names are left out; open the list for them.
     *
     * @param  Builder<HrAppraisal>  $appraisals
     * @return array{cells: array<string, array<string, list<string>>>, counts: array<string, array<string, int>>, unplaced: int}
     */
    public function nineBoxCounts(Builder $appraisals): array
    {
        $cells = [];
        $counts = [];

        foreach (['high', 'medium', 'low'] as $potential) {
            foreach (['low', 'mid', 'high'] as $performance) {
                $cells[$potential][$performance] = [];
                $counts[$potential][$performance] = 0;
            }
        }

        $total = (clone $appraisals)->count();
        $placed = 0;
        $rows = (clone $appraisals)
            ->whereNotNull('potential')
            ->whereRaw('coalesce(final_rating, calibrated_rating) is not null')
            ->selectRaw('potential, coalesce(final_rating, calibrated_rating) as current_rating, count(*) as people')
            ->groupBy('potential', DB::raw('coalesce(final_rating, calibrated_rating)'))
            ->toBase()
            ->get();

        foreach ($rows as $row) {
            if (! isset($counts[$row->potential])) {
                continue;
            }

            $counts[$row->potential][Scoring::performanceBand((float) $row->current_rating)] += (int) $row->people;
            $placed += (int) $row->people;
        }

        return ['cells' => $cells, 'counts' => $counts, 'unplaced' => $total - $placed];
    }

    /** The next level after the given one that has somebody in it, in the fixed order manager, second, head, HR. */
    private function nextLevel(User $person, string $level): string
    {
        $present = $this->access->levels($person);
        $order = array_keys(PerformanceAccess::LEVELS);

        foreach (array_slice($order, ((int) array_search($level, $order, true)) + 1) as $candidate) {
            if (array_key_exists($candidate, $present)) {
                return $candidate;
            }
        }

        return 'done';
    }

    private function tellNext(HrAppraisal $appraisal, string $next, User $actor): void
    {
        if ($next === 'done') {
            return;
        }

        foreach ($this->access->calibrators($appraisal->unsetRelation('calibrationSteps'))->where('id', '!=', $actor->id) as $holder) {
            $holder->notify(new HrNotice(
                HrNotice::APPRAISAL_STEP,
                $appraisal->user->name.'\'s rating is ready for calibration',
                'Confirm it or change it with a reason.',
                route('hr.performance.show', $appraisal),
            ));
        }
    }
}
