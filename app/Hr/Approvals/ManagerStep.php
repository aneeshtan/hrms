<?php

namespace App\Hr\Approvals;

use App\Models\HrApprovalEscalation;
use App\Models\HrApprovalStandIn;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The one place each module asks "may this actor act as the person's manager on this item". Besides the manager
 * themselves, two others may: the manager's delegate while a delegation runs (Delegations), and the person an item
 * was escalated to after waiting too long (Escalations). Both are recorded when they decide, so the item shows it was
 * decided on the manager's behalf.
 *
 * It covers the manager step of leave, trips, expense claims and attendance explanations, and nothing else: HR work,
 * pay and second-person approvals of money are never passed on. Who may SEE an item is not widened beyond the items
 * that wait for the actor this way.
 */
final class ManagerStep
{
    public const LEAVE = 'leave';

    public const TRIP = 'trip';

    public const CLAIM = 'claim';

    public const EXPLANATION = 'explanation';

    /** @var array<string, string> What each kind of item is called. */
    public const SUBJECTS = [
        self::LEAVE => 'Leave request',
        self::TRIP => 'Trip',
        self::CLAIM => 'Expense claim',
        self::EXPLANATION => 'Attendance explanation',
    ];

    /** The name of the manager step, on escalations and stand-ins. */
    public const STEP = 'manager';

    /** @var array<string, list<int>> */
    private array $escalated = [];

    public function __construct(private readonly Delegations $delegations) {}

    /**
     * How the actor stands in for the person's manager on this item: HrApprovalStandIn::DELEGATION or ESCALATION, or
     * null when they do not (the manager themselves included). Nobody stands in on their own item.
     */
    public function standIn(User $actor, User $person, string $subject, int $subjectId): ?string
    {
        if ($actor->id === $person->id) {
            return null;
        }

        $managerId = $person->reports_to_id;

        if ($managerId !== null && $managerId !== $actor->id && $managerId !== $person->id && $this->delegations->standsInFor($actor, $managerId)) {
            return HrApprovalStandIn::DELEGATION;
        }

        return in_array($subjectId, $this->escalatedIds($actor, $subject), true) ? HrApprovalStandIn::ESCALATION : null;
    }

    /** Whether the actor is the person's manager on this item, themselves or standing in. */
    public function actsAsManager(User $actor, User $person, string $subject, int $subjectId): bool
    {
        return $actor->id !== $person->id && ($person->reports_to_id === $actor->id || $this->standIn($actor, $person, $subject, $subjectId) !== null);
    }

    /**
     * The managers whose direct reports' items wait for the actor today: themselves and whoever named them their
     * delegate. For "waiting for your decision" lists.
     *
     * @return list<int>
     */
    public function managerIdsFor(User $actor): array
    {
        return array_values(array_unique([$actor->id, ...$this->delegations->delegatorIdsFor($actor)]));
    }

    /**
     * The items of a kind escalated to the actor by name. Whether each still waits is the module's to check.
     *
     * @return list<int>
     */
    public function escalatedIds(User $actor, string $subject): array
    {
        return $this->escalated[$actor->id.':'.$subject] ??= HrApprovalEscalation::query()
            ->where('target_id', $actor->id)->where('subject_type', $subject)->where('step', self::STEP)->whereNotNull('escalated_at')
            ->pluck('subject_id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * The people to tell about an item waiting for an approver, with the approver's active delegates added. Only the
     * delegates of $approverId (the line manager unless another is given) are added, and only when they are among
     * $people: HR told in a manager's place pass nothing on. The person the item is about is never added.
     *
     * @param  Collection<int, User>  $people
     * @return Collection<int, User>
     */
    public function withDelegates(Collection $people, User $person, ?int $approverId = null): Collection
    {
        $approverId ??= $person->reports_to_id;

        if ($approverId === null || ! $people->contains('id', $approverId)) {
            return $people;
        }

        return $people->concat($this->delegations->delegatesOf($approverId)->reject(fn (User $delegate): bool => $delegate->id === $person->id))
            ->unique('id')->values();
    }

    /**
     * Records that the actor decided the item in someone else's place, when they did. $onBehalfOf is the approver
     * stood in for: the line manager unless another is given.
     */
    public function record(string $subject, int $subjectId, User $actor, string $via, ?int $onBehalfOf, string $step = self::STEP): HrApprovalStandIn
    {
        return HrApprovalStandIn::query()->create([
            'subject_type' => $subject,
            'subject_id' => $subjectId,
            'step' => $step,
            'actor_id' => $actor->id,
            'on_behalf_of_id' => $onBehalfOf,
            'via' => $via,
        ]);
    }

    /** "on behalf of Mona Manager" or "after escalation", for a notice or a record; empty when nobody was stood in for. */
    public static function phrase(?string $via, ?string $onBehalfOfName): string
    {
        return match ($via) {
            HrApprovalStandIn::DELEGATION => ' on behalf of '.($onBehalfOfName ?? 'the manager'),
            HrApprovalStandIn::ESCALATION => ' after escalation'.($onBehalfOfName ? ', in place of '.$onBehalfOfName : ''),
            default => '',
        };
    }

    /**
     * What to show beside each item: who it was decided by in someone else's place, and for items still waiting,
     * whom it was escalated to and when.
     *
     * @param  iterable<int>  $subjectIds
     * @return array<int, list<string>>
     */
    public function notes(string $subject, iterable $subjectIds): array
    {
        $ids = collect($subjectIds)->map(fn ($id): int => (int) $id)->unique()->values()->all();

        if ($ids === []) {
            return [];
        }

        $notes = [];

        foreach (HrApprovalStandIn::query()->where('subject_type', $subject)->whereIn('subject_id', $ids)->with('actor:id,name', 'onBehalfOf:id,name')->orderBy('id')->get() as $standIn) {
            $notes[$standIn->subject_id][] = 'Decided by '.$standIn->actor?->name.self::phrase($standIn->via, $standIn->onBehalfOf?->name);
        }

        foreach (HrApprovalEscalation::query()->where('subject_type', $subject)->whereIn('subject_id', $ids)->whereNotNull('escalated_at')->with('targetPerson:id,name')->get() as $escalation) {
            $notes[$escalation->subject_id][] = 'Escalated to '.($escalation->targetPerson?->name ?? 'HR').' on '.$escalation->escalated_at->format('j M Y');
        }

        return $notes;
    }
}
