<?php

namespace App\Hr\Approvals;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Models\HrApprovalDelegation;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Team\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * "While I am away, this colleague decides for me." A person who approves things names a delegate for a range of
 * days, on HR Centre; HR may name one for someone they look after. While it runs, whatever waits for the person at a
 * manager step (leave, trips, expense claims, attendance explanations) also waits for the delegate, who may decide
 * it; the record then says it was decided on the person's behalf (ManagerStep).
 *
 * The rules: the delegate is an active member of staff other than the person; nobody decides their own request, as a
 * delegate or otherwise; there are no chains, so a delegate's own delegate inherits nothing of what was delegated to
 * them; and a delegation covers manager-step decisions only, never HR work, pay or a second-person approval of money.
 * One person has at most one delegation over any one day.
 */
final class Delegations
{
    /** The longest a delegation may run, in days. */
    public const MAX_DAYS = 366;

    /** @var array<string, list<int>> Who each actor stands in for on a day, looked up once per instance. */
    private array $delegators = [];

    public function __construct(private readonly AuditLogger $audit) {}

    /** Whether the actor decides for this manager on the day (today when none is given): they are the manager, or the manager's delegate. */
    public function standsInFor(User $actor, ?int $managerId, ?CarbonImmutable $on = null): bool
    {
        return $managerId !== null && ($actor->id === $managerId || in_array($managerId, $this->delegatorIdsFor($actor, $on), true));
    }

    /**
     * The people who named the actor their delegate for the day (today when none is given). Never the actor; never
     * anyone further up a chain.
     *
     * @return list<int>
     */
    public function delegatorIdsFor(User $actor, ?CarbonImmutable $on = null): array
    {
        $day = $on ?? LeaveDesk::today();

        return $this->delegators[$actor->id.'@'.$day->toDateString()] ??= HrApprovalDelegation::query()
            ->activeOn($day)
            ->where('delegate_id', $actor->id)
            ->where('delegator_id', '!=', $actor->id)
            ->pluck('delegator_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
    }

    /**
     * The active delegates deciding for this person on the day (today when none is given).
     *
     * @return Collection<int, User>
     */
    public function delegatesOf(?int $delegatorId, ?CarbonImmutable $on = null): Collection
    {
        if ($delegatorId === null) {
            return collect();
        }

        $ids = HrApprovalDelegation::query()->activeOn($on ?? LeaveDesk::today())->where('delegator_id', $delegatorId)->pluck('delegate_id');

        return $ids->isEmpty() ? collect() : Departments::staff(User::query())->whereKey($ids->all())->get();
    }

    /** May change or end this person's delegations: the person themselves, or HR who look after them. */
    public function mayManageFor(User $actor, User $delegator): bool
    {
        return $actor->id === $delegator->id || app(HrAccess::class)->managesPerson($actor, $delegator);
    }

    /**
     * Names a delegate for the person from one date to another, both included.
     *
     * @throws LeaveDenied when a rule above is not met
     */
    public function name(User $delegator, int $delegateId, string $startsOn, string $endsOn, ?string $note, User $actor): HrApprovalDelegation
    {
        if (! $this->mayManageFor($actor, $delegator)) {
            throw new LeaveDenied('Only the person, or HR who look after them, names who decides for them.');
        }

        if ($delegateId === $delegator->id) {
            throw new LeaveDenied('Choose someone other than '.($actor->id === $delegator->id ? 'yourself' : $delegator->name).'.');
        }

        $delegate = Departments::staff(User::query())->whereKey($delegateId)->first();

        if ($delegate === null) {
            throw new LeaveDenied('The delegate must be an active member of staff.');
        }

        $from = CarbonImmutable::parse($startsOn)->startOfDay();
        $to = CarbonImmutable::parse($endsOn)->startOfDay();

        if ($to->lessThan($from)) {
            throw new LeaveDenied('The last day must be on or after the first day.');
        }

        if ($to->lessThan(LeaveDesk::today())) {
            throw new LeaveDenied('Those dates are already over.');
        }

        if ($from->diffInDays($to) + 1 > self::MAX_DAYS) {
            throw new LeaveDenied('A delegation runs for at most a year. Name it again when it ends.');
        }

        $overlap = HrApprovalDelegation::query()->where('delegator_id', $delegator->id)->whereNull('ended_at')
            ->whereDate('starts_on', '<=', $to->toDateString())->whereDate('ends_on', '>=', $from->toDateString())
            ->with('delegate:id,name')->first();

        if ($overlap !== null) {
            throw new LeaveDenied(($actor->id === $delegator->id ? 'You already have' : $delegator->name.' already has').' '.$overlap->delegate?->name.' deciding from '.$overlap->starts_on->format('j M Y').' to '.$overlap->ends_on->format('j M Y').'. End that one first, or choose other dates.');
        }

        $delegation = HrApprovalDelegation::query()->create([
            'delegator_id' => $delegator->id,
            'delegate_id' => $delegate->id,
            'starts_on' => $from->toDateString(),
            'ends_on' => $to->toDateString(),
            'note' => ($note ?? '') === '' ? null : $note,
            'created_by' => $actor->id,
        ]);
        $this->delegators = [];

        $this->audit->record('hr_delegation_named', $actor, 'hr_approval_delegation', $delegation->id, null, $this->facts($delegation));

        $delegate->notify(new HrNotice(
            HrNotice::APPROVAL_DELEGATED,
            $delegator->name.' named you to decide for them',
            'From '.$from->format('j M Y').' to '.$to->format('j M Y').', what waits for '.$delegator->name.' as a manager (leave, trips, expense claims, attendance explanations) also waits for you.'.($delegation->note ? ' '.$delegation->note : ''),
            route('hr.index').'#standing-in',
        ));

        if ($actor->id !== $delegator->id) {
            $delegator->notify(new HrNotice(
                HrNotice::APPROVAL_DELEGATED,
                $delegate->name.' decides for you while you are away',
                $actor->name.' in HR named '.$delegate->name.' from '.$from->format('j M Y').' to '.$to->format('j M Y').'. You can end it on HR Centre.',
                route('hr.index').'#delegation',
            ));
        }

        return $delegation;
    }

    /** Ends a delegation now; one that had not started yet is cancelled. */
    public function end(HrApprovalDelegation $delegation, User $actor): HrApprovalDelegation
    {
        $delegator = $delegation->delegator;

        if ($delegator === null || ! $this->mayManageFor($actor, $delegator)) {
            throw new LeaveDenied('Only the person, or HR who look after them, ends their delegation.');
        }

        if ($delegation->ended_at !== null || $delegation->ends_on->lessThan(LeaveDesk::today())) {
            throw new LeaveDenied('This delegation is already over.');
        }

        $before = $this->facts($delegation);
        $delegation->update(['ended_at' => now(), 'ended_by' => $actor->id]);
        $this->delegators = [];
        $this->audit->record('hr_delegation_ended', $actor, 'hr_approval_delegation', $delegation->id, $before, $this->facts($delegation));

        if ($delegation->delegate_id !== $actor->id) {
            $delegation->delegate?->notify(new HrNotice(
                HrNotice::APPROVAL_DELEGATED,
                'You no longer decide for '.$delegator->name,
                'The delegation from '.$delegation->starts_on->format('j M Y').' to '.$delegation->ends_on->format('j M Y').' was ended by '.$actor->name.'.',
                route('hr.index'),
            ));
        }

        return $delegation;
    }

    /**
     * The person's own delegations that run today or later, soonest first.
     *
     * @return Collection<int, HrApprovalDelegation>
     */
    public function of(User $delegator): Collection
    {
        return HrApprovalDelegation::query()->currentOrComing(LeaveDesk::today())->where('delegator_id', $delegator->id)
            ->with('delegate:id,name')->orderBy('starts_on')->get();
    }

    /**
     * The delegations naming this person that run today or later, soonest first.
     *
     * @return Collection<int, HrApprovalDelegation>
     */
    public function to(User $delegate): Collection
    {
        return HrApprovalDelegation::query()->currentOrComing(LeaveDesk::today())->where('delegate_id', $delegate->id)
            ->with('delegator:id,name')->orderBy('starts_on')->get();
    }

    /**
     * The delegations that run today or later of the people the HR person looks after, soonest first.
     *
     * @return Collection<int, HrApprovalDelegation>
     */
    public function inScopeOf(User $actor, int $limit = 200): Collection
    {
        $scope = app(HrAccess::class)->managed($actor);

        if ($scope->isEmpty()) {
            return collect();
        }

        return $scope->constrainByUser(HrApprovalDelegation::query()->currentOrComing(LeaveDesk::today()), 'delegator_id')
            ->with('delegator:id,name', 'delegate:id,name', 'creator:id,name')->orderBy('starts_on')->limit($limit)->get();
    }

    /** @return array<string, mixed> */
    private function facts(HrApprovalDelegation $delegation): array
    {
        return [
            'delegator_id' => $delegation->delegator_id,
            'delegate_id' => $delegation->delegate_id,
            'starts_on' => $delegation->starts_on->toDateString(),
            'ends_on' => $delegation->ends_on->toDateString(),
            'ended_at' => $delegation->ended_at?->toDateTimeString(),
        ];
    }
}
