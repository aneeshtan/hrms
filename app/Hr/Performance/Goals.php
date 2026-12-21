<?php

namespace App\Hr\Performance;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Models\HrAppraisal;
use App\Models\HrAppraisalCycle;
use App\Models\HrGoal;
use App\Models\User;
use App\Notifications\HrNotice;
use Illuminate\Support\Collection;

/**
 * Goal setting and the mid-year check-in. A person drafts their goals, whose weights add up to 100, and sends them to
 * their manager, who approves them or returns them with a comment. Approved goals are locked: only the manager can
 * reopen them. At mid-year the person and the manager each write a short progress note on every goal.
 */
final class Goals
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PerformanceAccess $access,
        private readonly HrAccess $hrAccess,
    ) {}

    /**
     * @param  array{title: string, measure?: string|null, weight: int|string, due_on?: string|null, parent_id?: int|string|null}  $input
     */
    public function add(HrAppraisal $appraisal, array $input, User $actor): HrGoal
    {
        $this->assertEditable($appraisal, $actor);

        $goal = $appraisal->goals()->create($this->fields($appraisal, $input));
        $this->audit->record('hr_goal_added', $actor, 'hr_goal', $goal->id, null, ['appraisal_id' => $appraisal->id, 'weight' => $goal->weight]);

        return $goal;
    }

    /**
     * @param  array{title: string, measure?: string|null, weight: int|string, due_on?: string|null, parent_id?: int|string|null}  $input
     */
    public function update(HrGoal $goal, array $input, User $actor): HrGoal
    {
        $appraisal = $goal->appraisal;
        $this->assertEditable($appraisal, $actor);

        $before = $goal->only(['title', 'weight', 'parent_id']);
        $goal->update($this->fields($appraisal, $input));
        $this->audit->record('hr_goal_changed', $actor, 'hr_goal', $goal->id, $before, $goal->only(['title', 'weight', 'parent_id']));

        return $goal;
    }

    public function remove(HrGoal $goal, User $actor): void
    {
        $this->assertEditable($goal->appraisal, $actor);

        HrGoal::query()->where('parent_id', $goal->id)->update(['parent_id' => null]);
        $goal->delete();
        $this->audit->record('hr_goal_removed', $actor, 'hr_goal', $goal->id, ['title' => $goal->title, 'weight' => $goal->weight], null, ['appraisal_id' => $goal->appraisal_id]);
    }

    /** The person sends their goals to their manager. The weights must add up to exactly 100. */
    public function submit(HrAppraisal $appraisal, User $actor): void
    {
        $this->assertEditable($appraisal, $actor);

        $goals = $appraisal->goals()->get();

        if ($goals->isEmpty()) {
            throw new LeaveDenied('Add at least one goal before sending them to your manager.');
        }

        $total = (int) $goals->sum('weight');

        if ($total !== 100) {
            throw new LeaveDenied('The weights of your goals add up to '.$total.'%. They must add up to 100%.');
        }

        $appraisal->update(['goals_status' => HrAppraisal::GOALS_SUBMITTED]);
        $this->audit->record('hr_goals_submitted', $actor, 'hr_appraisal', $appraisal->id, null, ['goals' => $goals->count()]);

        $manager = $this->access->chain($appraisal->user)['manager'];
        $deciders = $manager !== null ? collect([$manager]) : $this->hrAccess->hrPeople(about: $appraisal->user)->where('id', '!=', $actor->id);

        foreach ($deciders as $decider) {
            $decider->notify(new HrNotice(HrNotice::APPRAISAL_STEP, $actor->name.'\'s goals are waiting for you', 'Approve them, or return them with a comment.', route('hr.performance.show', $appraisal)));
        }
    }

    /**
     * The manager approves submitted goals, returns them with a comment, or reopens approved goals for changes.
     *
     * @param  'approve'|'return'|'reopen'  $decision
     */
    public function decide(HrAppraisal $appraisal, string $decision, ?string $comment, User $actor): void
    {
        $person = $appraisal->user;

        if (! $this->access->canRateAsManager($actor, $person)) {
            throw new LeaveDenied($actor->id === $person->id ? 'Your manager approves your goals, not you.' : 'Only the person\'s manager approves or reopens their goals.');
        }

        $this->assertPhase($appraisal->cycle, [HrAppraisalCycle::GOAL_SETTING, HrAppraisalCycle::MID_YEAR]);
        $comment = trim((string) $comment) === '' ? null : trim((string) $comment);

        if ($decision === 'approve') {
            if ($appraisal->goals_status !== HrAppraisal::GOALS_SUBMITTED) {
                throw new LeaveDenied('These goals have not been sent for approval.');
            }

            $appraisal->update(['goals_status' => HrAppraisal::GOALS_APPROVED, 'goals_approved_at' => now(), 'goals_comment' => $comment]);
            $title = 'Your goals are approved';
        } else {
            if ($comment === null) {
                throw new LeaveDenied('Say what should change, so the person knows what to do.');
            }

            $expected = $decision === 'return' ? HrAppraisal::GOALS_SUBMITTED : HrAppraisal::GOALS_APPROVED;

            if ($appraisal->goals_status !== $expected) {
                throw new LeaveDenied($decision === 'return' ? 'These goals have not been sent for approval.' : 'Only approved goals are reopened.');
            }

            $appraisal->update(['goals_status' => HrAppraisal::GOALS_RETURNED, 'goals_approved_at' => null, 'goals_comment' => $comment]);
            $title = $decision === 'return' ? 'Your goals were returned for changes' : 'Your goals were reopened for changes';
        }

        $this->audit->record('hr_goals_'.($decision === 'approve' ? 'approved' : ($decision === 'return' ? 'returned' : 'reopened')), $actor, 'hr_appraisal', $appraisal->id, null, ['user_id' => $person->id]);
        $person->notify(new HrNotice(HrNotice::APPRAISAL_STEP, $title, $comment ?? 'You can now see them on your appraisal.', route('hr.performance.show', $appraisal)));
    }

    /**
     * Saves mid-year progress notes: the person's own, or the manager's.
     *
     * @param  array<int|string, string|null>  $notes  By goal id.
     */
    public function checkIn(HrAppraisal $appraisal, array $notes, User $actor): void
    {
        $this->assertPhase($appraisal->cycle, [HrAppraisalCycle::MID_YEAR]);

        $column = match (true) {
            $actor->id === $appraisal->user_id => 'mid_self_note',
            $this->access->canRateAsManager($actor, $appraisal->user) => 'mid_manager_note',
            default => throw new LeaveDenied('Only the person and their manager write check-in notes.'),
        };

        foreach ($appraisal->goals()->get() as $goal) {
            if (array_key_exists($goal->id, $notes)) {
                $note = trim((string) $notes[$goal->id]);
                $goal->update([$column => $note === '' ? null : mb_substr($note, 0, 1000)]);
            }
        }

        $this->audit->record('hr_check_in_saved', $actor, 'hr_appraisal', $appraisal->id, null, ['as' => $column === 'mid_self_note' ? 'person' : 'manager']);
    }

    /**
     * The manager's goals in the same cycle that a person's goal may hang under.
     *
     * @return Collection<int, HrGoal>
     */
    public function parentChoices(HrAppraisal $appraisal): Collection
    {
        $manager = $this->access->chain($appraisal->user)['manager'];

        if ($manager === null) {
            return collect();
        }

        return HrGoal::query()
            ->whereHas('appraisal', fn ($query) => $query->where('cycle_id', $appraisal->cycle_id)->where('user_id', $manager->id))
            ->orderBy('id')
            ->get(['id', 'title']);
    }

    private function assertEditable(HrAppraisal $appraisal, User $actor): void
    {
        if ($actor->id !== $appraisal->user_id) {
            throw new LeaveDenied('Only the person writes their own goals.');
        }

        $this->assertPhase($appraisal->cycle, [HrAppraisalCycle::GOAL_SETTING, HrAppraisalCycle::MID_YEAR]);

        if ($appraisal->cycle->status === HrAppraisalCycle::MID_YEAR && $appraisal->goals_status === HrAppraisal::GOALS_DRAFT) {
            throw new LeaveDenied('Goal setting has closed. Ask your manager or HR.');
        }

        if ($appraisal->goalsLocked()) {
            throw new LeaveDenied($appraisal->goals_status === HrAppraisal::GOALS_APPROVED
                ? 'Your goals are approved and locked. Only your manager can reopen them.'
                : 'Your goals are with your manager. Wait for them to approve or return them.');
        }
    }

    /**
     * @param  list<string>  $phases
     */
    private function assertPhase(HrAppraisalCycle $cycle, array $phases): void
    {
        if (! in_array($cycle->status, $phases, true)) {
            throw new LeaveDenied('This cannot be done while the cycle is in the '.lcfirst($cycle->phaseLabel()).' phase.');
        }
    }

    /**
     * @param  array{title: string, measure?: string|null, weight: int|string, due_on?: string|null, parent_id?: int|string|null}  $input
     * @return array<string, mixed>
     */
    private function fields(HrAppraisal $appraisal, array $input): array
    {
        $parentId = ($input['parent_id'] ?? null) ? (int) $input['parent_id'] : null;

        if ($parentId !== null && ! $this->parentChoices($appraisal)->contains('id', $parentId)) {
            throw new LeaveDenied('A goal can only sit under one of your manager\'s goals in this cycle.');
        }

        return [
            'title' => trim($input['title']),
            'measure' => trim((string) ($input['measure'] ?? '')) ?: null,
            'weight' => (int) $input['weight'],
            'due_on' => ($input['due_on'] ?? null) ?: null,
            'parent_id' => $parentId,
        ];
    }
}
