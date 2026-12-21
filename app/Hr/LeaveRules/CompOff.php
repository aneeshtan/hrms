<?php

namespace App\Hr\LeaveRules;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Models\HrCompOffCredit;
use App\Models\HrCompOffUse;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Comp off: time off earned by working on a weekend day or a public holiday. A person asks for credit, before or
 * after working the day; their manager or HR approves it; approved credit can be taken as comp-off leave until it
 * expires three months after the day worked. Leave draws on the oldest credit first, and gives it back when the
 * leave is declined or cancelled.
 */
final class CompOff
{
    /** Credit lasts this many months from the day worked. */
    public const EXPIRY_MONTHS = 3;

    public function __construct(
        private readonly LeaveCalendar $calendar,
        private readonly HrAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    /** The last day credit for work on $workedOn can be used. */
    public static function expiryFor(CarbonImmutable $workedOn): CarbonImmutable
    {
        return $workedOn->addMonthsNoOverflow(self::EXPIRY_MONTHS);
    }

    /**
     * Records a request for credit and tells whoever decides it.
     *
     * @param  array{worked_on: string, half_day?: bool, reason: string}  $input
     * @param  Collection<int, User>  $deciders  Who is told: the person's manager, or HR.
     */
    public function request(User $person, array $input, Collection $deciders): HrCompOffCredit
    {
        if ($person->employeeProfile?->isConsultant()) {
            throw new LeaveDenied('Comp off does not apply to consultants. Agree time away with the person you report to.');
        }

        $this->calendar->forget();
        $workedOn = CarbonImmutable::parse($input['worked_on'])->startOfDay();
        $expiresOn = self::expiryFor($workedOn);

        if ($expiresOn->lessThan(LeaveDesk::today())) {
            throw new LeaveDenied('That day was more than '.self::EXPIRY_MONTHS.' months ago, so its comp-off credit has already expired.');
        }

        if (! $this->calendar->isDayOff($person, $workedOn)) {
            throw new LeaveDenied($workedOn->format('l j M Y').' is a normal working day for you. Comp-off credit is for work on a weekend day or a public holiday.');
        }

        $already = $person->compOffCredits()
            ->whereIn('status', [HrCompOffCredit::PENDING, HrCompOffCredit::APPROVED])
            ->whereDate('worked_on', $workedOn->toDateString())
            ->exists();

        if ($already) {
            throw new LeaveDenied('You already asked for comp-off credit for '.$workedOn->format('j M Y').'.');
        }

        $credit = $person->compOffCredits()->create([
            'worked_on' => $workedOn->toDateString(),
            'days' => ($input['half_day'] ?? false) ? 0.5 : 1.0,
            'reason' => $input['reason'],
            'status' => HrCompOffCredit::PENDING,
            'expires_on' => $expiresOn->toDateString(),
        ]);

        $this->audit->record('hr_comp_off_requested', $person, 'hr_comp_off_credit', $credit->id, null, $this->facts($credit));

        foreach ($deciders as $decider) {
            $decider->notify(new HrNotice(
                HrNotice::COMP_OFF_REQUESTED,
                'Comp-off credit asked for by '.$person->name,
                LeaveDesk::days($credit->days).' for work on '.$workedOn->format('l j M Y').'. Approve or decline it on HR Centre.',
                route('hr.index').'#comp-off-decide',
            ));
        }

        return $credit;
    }

    /** The person's manager or their HR decides; nobody decides their own credit. */
    public function canDecide(User $actor, HrCompOffCredit $credit): bool
    {
        $person = $credit->user;

        if ($credit->user_id === $actor->id || $person === null) {
            return false;
        }

        return $person->reports_to_id === $actor->id || $this->access->managesPerson($actor, $person);
    }

    public function decide(HrCompOffCredit $credit, User $actor, bool $approve, ?string $note = null): HrCompOffCredit
    {
        if (! $this->canDecide($actor, $credit)) {
            throw new LeaveDenied('Only the person\'s manager or HR decides comp-off credit.');
        }

        if ($credit->status !== HrCompOffCredit::PENDING) {
            throw new LeaveDenied('This credit was already '.strtolower(HrCompOffCredit::STATUSES[$credit->status] ?? $credit->status).'.');
        }

        $before = $this->facts($credit);
        $credit->update([
            'status' => $approve ? HrCompOffCredit::APPROVED : HrCompOffCredit::DECLINED,
            'decided_by' => $actor->id,
            'decided_at' => now(),
            'decision_note' => $note,
        ]);

        $this->audit->record('hr_comp_off_'.($approve ? 'approved' : 'declined'), $actor, 'hr_comp_off_credit', $credit->id, $before, $this->facts($credit));

        $credit->user?->notify(new HrNotice(
            HrNotice::COMP_OFF_DECIDED,
            'Comp-off credit '.($approve ? 'approved' : 'declined'),
            LeaveDesk::days($credit->days).' for '.$credit->worked_on->format('j M Y').', '.($approve ? 'approved' : 'declined').' by '.$actor->name
                .($approve ? '. Use it by '.$credit->expires_on->format('j M Y').'.' : ($note ? ': '.$note : '.')),
            route('hr.index').'#comp-off',
        ));

        return $credit;
    }

    /**
     * Approved credit a person can still use on a date: not expired by then and not used up, oldest first.
     *
     * @return Collection<int, HrCompOffCredit>
     */
    public function usable(User $person, CarbonImmutable $on): Collection
    {
        return $person->compOffCredits()
            ->where('status', HrCompOffCredit::APPROVED)
            ->whereDate('expires_on', '>=', $on->toDateString())
            ->with('uses')
            ->orderBy('worked_on')
            ->orderBy('id')
            ->get()
            ->filter(fn (HrCompOffCredit $credit): bool => $credit->remaining() > 0)
            ->values();
    }

    /** The comp-off days a person can use on a date (today when none is given). */
    public function available(User $person, ?CarbonImmutable $on = null): float
    {
        return (float) $this->usable($person, $on ?? LeaveDesk::today())->sum(fn (HrCompOffCredit $credit): float => $credit->remaining());
    }

    /**
     * Sets the days of a comp-off leave request against the person's credit, oldest first. Credit counts when it has
     * not expired by the first day of the leave and the day it was earned on is not after it.
     *
     * @throws LeaveDenied when the credit does not cover the request
     */
    public function allocate(LeaveRequest $leave): void
    {
        $person = $leave->user;
        HrCompOffCredit::query()->where('user_id', $person->id)->lockForUpdate()->pluck('id');
        $credits = $this->usable($person, $leave->starts_on)
            ->filter(fn (HrCompOffCredit $credit): bool => $credit->worked_on->lessThanOrEqualTo($leave->starts_on));
        $have = (float) $credits->sum(fn (HrCompOffCredit $credit): float => $credit->remaining());

        if ($have + 1e-9 < $leave->days) {
            throw new LeaveDenied($have > 0
                ? 'You have '.LeaveDesk::days($have).' of comp-off credit you can use on '.$leave->starts_on->format('j M Y').', and this request needs '.LeaveDesk::days($leave->days).'.'
                : 'You have no comp-off credit you can use on '.$leave->starts_on->format('j M Y').'. Ask for credit for a weekend day or public holiday you worked first; it lasts '.self::EXPIRY_MONTHS.' months.');
        }

        $needed = $leave->days;

        foreach ($credits as $credit) {
            if ($needed <= 0) {
                break;
            }

            $take = min($needed, $credit->remaining());
            HrCompOffUse::query()->create(['credit_id' => $credit->id, 'leave_request_id' => $leave->id, 'days' => $take]);
            $needed -= $take;
        }
    }

    /** Gives back the credit a leave request drew on, when it is declined or cancelled. */
    public function release(LeaveRequest $leave): void
    {
        HrCompOffUse::query()->where('leave_request_id', $leave->id)->delete();
    }

    /**
     * A person's own credits, newest first, with what is left of each.
     *
     * @return Collection<int, HrCompOffCredit>
     */
    public function mine(User $person): Collection
    {
        return $person->compOffCredits()->with('uses', 'decider:id,name')->orderByDesc('worked_on')->limit(20)->get();
    }

    /**
     * The credits waiting for this person's decision: their direct reports', and for HR those of the people they look
     * after. Never their own.
     *
     * @return Collection<int, HrCompOffCredit>
     */
    public function waitingFor(User $viewer): Collection
    {
        $scope = $this->access->managed($viewer);
        $reports = User::query()->where('reports_to_id', $viewer->id)->select('id');

        return HrCompOffCredit::query()
            ->where('status', HrCompOffCredit::PENDING)
            ->where('user_id', '!=', $viewer->id)
            ->when(! $scope->isAll(), fn ($query) => $query->where(fn ($mine) => $mine
                ->whereIn('user_id', $reports)
                ->when(! $scope->isEmpty(), fn ($or) => $or->orWhere(fn ($hr) => $scope->constrainByUser($hr, 'user_id')))))
            ->with('user:id,name,reports_to_id')
            ->orderBy('worked_on')
            ->get();
    }

    /** @return array<string, mixed> */
    private function facts(HrCompOffCredit $credit): array
    {
        return [
            'user_id' => $credit->user_id,
            'worked_on' => $credit->worked_on->toDateString(),
            'days' => $credit->days,
            'status' => $credit->status,
            'expires_on' => $credit->expires_on->toDateString(),
        ];
    }
}
