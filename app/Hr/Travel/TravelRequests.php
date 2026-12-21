<?php

namespace App\Hr\Travel;

use App\Audit\AuditLogger;
use App\Hr\Approvals\ApprovalSettings;
use App\Hr\Approvals\ManagerStep;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\LeaveRules\LeaveCalendar;
use App\Models\Department;
use App\Models\HrTravelBand;
use App\Models\HrTravelRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Business trips. A person asks a set number of working days before leaving (TravelPolicy::leadWorkingDays, 14 unless HR changes it), or says why it is urgent. Their manager
 * approves it; the head of their department approves it next when it is abroad or the class asked for is above the
 * policy; then the travel desk (HR) books it. HR may stand in at either step, but whoever approved the manager step
 * does not also take the head step. Nobody approves their own trip.
 *
 * While the manager is away their delegate approves at the manager step, and so does the person a trip was escalated
 * to (App\Hr\Approvals\ManagerStep). HR may set, per company, that the head also approves every trip, or every trip
 * whose cash advance is above an amount in US dollars (App\Hr\Approvals\ApprovalSettings); with nothing set, the rule
 * above holds unchanged.
 */
final class TravelRequests
{
    /** Working days a trip must be asked for ahead of departure, unless it is urgent. */
    public const LEAD_WORKING_DAYS = TravelPolicy::DEFAULT_LEAD_DAYS;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly TravelPolicy $policy,
        private readonly LeaveCalendar $calendar,
        private readonly TravelNotices $notices,
        private readonly ManagerStep $managerStep,
        private readonly ApprovalSettings $settings,
        private readonly ExchangeRates $rates,
    ) {}

    /**
     * Records a trip for the person, as a draft or submitted straight away.
     *
     * @param  array{purpose: string, city: string, country: string, starts_on: string, ends_on: string, travel_class: string, flight_hours?: mixed, hotel_nights?: mixed, advance_requested?: mixed, advance_currency?: string|null, notes?: string|null, urgent_reason?: string|null}  $input
     */
    public function raise(User $person, array $input, bool $submit): HrTravelRequest
    {
        return DB::transaction(fn (): HrTravelRequest => $this->record($person, $input, $submit));
    }

    /**
     * @param  array{purpose: string, city: string, country: string, starts_on: string, ends_on: string, travel_class: string, flight_hours?: mixed, hotel_nights?: mixed, advance_requested?: mixed, advance_currency?: string|null, notes?: string|null, urgent_reason?: string|null}  $input
     */
    private function record(User $person, array $input, bool $submit): HrTravelRequest
    {
        $country = strtoupper(trim($input['country']));
        $zone = $this->policy->zoneFor($country);
        $advance = (float) ($input['advance_requested'] ?? 0);

        $trip = new HrTravelRequest([
            'user_id' => $person->id,
            'purpose' => trim($input['purpose']),
            'city' => trim($input['city']),
            'country' => $country,
            'hr_travel_zone_id' => $zone?->id,
            'is_international' => $country !== $this->policy->homeCountry($person),
            'starts_on' => $input['starts_on'],
            'ends_on' => $input['ends_on'],
            'travel_class' => $input['travel_class'],
            'flight_hours' => ($input['flight_hours'] ?? '') === '' || $input['flight_hours'] === null ? null : number_format((float) $input['flight_hours'], 2, '.', ''),
            'hotel_nights' => (int) ($input['hotel_nights'] ?? 0),
            'advance_requested' => $advance > 0 ? number_format($advance, 2, '.', '') : null,
            'advance_currency' => strtoupper((string) (($input['advance_currency'] ?? null) ?: TravelPolicy::CURRENCY)),
            'notes' => ($input['notes'] ?? '') === '' ? null : $input['notes'],
            'status' => HrTravelRequest::DRAFT,
        ]);
        $trip->setRelation('user', $person);
        $trip->class_above_entitlement = $this->policy->entitlement($trip)['above'];
        $trip->save();

        $this->audit->record('hr_travel_requested', $person, 'hr_travel_request', $trip->id, null, [
            'user_id' => $person->id, 'country' => $trip->country, 'starts_on' => $trip->starts_on->toDateString(),
        ]);

        if ($submit) {
            $this->submit($trip, $person, $input['urgent_reason'] ?? null);
        }

        return $trip;
    }

    /** Working days from tomorrow up to the day before departure, by the person's own working week and holidays. */
    public function leadWorkingDays(User $person, CarbonImmutable $departure): int
    {
        $from = LeaveDesk::today()->addDay();
        $to = $departure->subDay();

        return $to->lessThan($from) ? 0 : (int) $this->calendar->days($person, $from, $to, false, 'working');
    }

    /** The first departure date that needs no urgent reason if asked for today. */
    public function earliestNormalDeparture(User $person): CarbonImmutable
    {
        $needed = $this->policy->leadWorkingDays();
        $day = LeaveDesk::today()->addDays(max(1, $needed));

        while ($this->leadWorkingDays($person, $day) < $needed) {
            $day = $day->addDay();
        }

        return $day;
    }

    /** Sends a draft to the manager. Asked for late, it goes only with an urgent reason and is flagged. */
    public function submit(HrTravelRequest $trip, User $actor, ?string $urgentReason): HrTravelRequest
    {
        if ($trip->user_id !== $actor->id) {
            throw new LeaveDenied('Only the person travelling submits their trip.');
        }

        if ($trip->status !== HrTravelRequest::DRAFT) {
            throw new LeaveDenied('This trip was already submitted.');
        }

        if (! $trip->starts_on->greaterThan(LeaveDesk::today())) {
            throw new LeaveDenied('The trip must start after today.');
        }

        $urgentReason = trim((string) $urgentReason);
        $lead = $this->leadWorkingDays($actor, $trip->starts_on);
        $needed = $this->policy->leadWorkingDays();
        $late = $lead < $needed;

        if ($late && $urgentReason === '') {
            throw new LeaveDenied('Trips are asked for at least '.$needed.' working days before departure. This one is '.$lead.' working days ahead: say why it is urgent.');
        }

        $trip->update([
            'status' => HrTravelRequest::WAITING_MANAGER,
            'is_urgent' => $late,
            'urgent_reason' => $late ? $urgentReason : null,
            'submitted_at' => now(),
        ]);

        $this->audit->record('hr_travel_submitted', $actor, 'hr_travel_request', $trip->id, null, ['is_urgent' => $late, 'lead_working_days' => $lead]);
        $this->notices->tripWaiting($trip, $this->managerStep($trip));

        return $trip;
    }

    /**
     * Whether the department head approves this trip: it is abroad, or the class asked for is above the policy; and,
     * where HR set it for the traveller's company, every trip or every trip whose cash advance is above an amount in
     * US dollars (an advance in a currency without a rate counts as above it).
     */
    public function needsHead(HrTravelRequest $trip): bool
    {
        if ($trip->is_international || $trip->class_above_entitlement) {
            return true;
        }

        $setting = $trip->user === null ? ['mode' => ApprovalSettings::TRIP_HEAD_DEFAULT, 'over_usd' => null] : $this->settings->tripHead($trip->user);

        return match ($setting['mode']) {
            ApprovalSettings::TRIP_HEAD_ALWAYS => true,
            ApprovalSettings::TRIP_HEAD_OVER => $this->advanceInUsd($trip) > (float) $setting['over_usd'],
            default => false,
        };
    }

    /** The cash advance asked for, in US dollars; infinite when its currency has no rate, so a limit counts it as above. */
    private function advanceInUsd(HrTravelRequest $trip): float
    {
        $amount = (float) ($trip->advance_requested ?? 0);
        $currency = strtoupper((string) ($trip->advance_currency ?: TravelPolicy::CURRENCY));

        if ($amount <= 0 || $currency === TravelPolicy::CURRENCY) {
            return $amount;
        }

        $rate = $this->rates->rate($currency, TravelPolicy::CURRENCY);

        return $rate === null ? INF : $amount * $rate;
    }

    /** The head of the traveller's department, when there is one and it is not the traveller. */
    public function headOf(HrTravelRequest $trip): ?User
    {
        $departmentId = $trip->user?->department_id;
        $head = $departmentId === null ? null : Department::query()->active()->with('head')->find($departmentId)?->head;

        return $head !== null && $head->is_active && $head->id !== $trip->user_id ? $head : null;
    }

    /** Whether the actor may approve or decline the trip at the step it is waiting at. */
    public function canDecide(User $actor, HrTravelRequest $trip): bool
    {
        if ($trip->user_id === $actor->id) {
            return false;
        }

        return match ($trip->status) {
            HrTravelRequest::WAITING_MANAGER => $this->isTheirHr($actor, $trip) || ($trip->user !== null && $this->managerStep->actsAsManager($actor, $trip->user, ManagerStep::TRIP, $trip->id)),
            HrTravelRequest::WAITING_HEAD => $trip->manager_approved_by !== $actor->id
                && ($this->isTheirHr($actor, $trip) || $this->headOf($trip)?->id === $actor->id),
            default => false,
        };
    }

    /**
     * Approves the step the trip waits at. A class above the policy goes only when the head (or HR at the head's step)
     * confirms it explicitly.
     */
    public function approve(HrTravelRequest $trip, User $actor, bool $confirmsClass): HrTravelRequest
    {
        $this->assertDecidable($trip, $actor);
        $step = $trip->status;

        if ($step === HrTravelRequest::WAITING_MANAGER) {
            $this->recordStandIn($trip, $actor);
            $trip->fill(['manager_approved_by' => $actor->id, 'manager_approved_at' => now()]);
            $head = $this->headOf($trip);
            // A head who approves as the manager does not approve a second time.
            $headStepToo = $this->needsHead($trip) && $head !== null && $head->id === $actor->id;

            if ($this->needsHead($trip) && ! $headStepToo) {
                $trip->status = HrTravelRequest::WAITING_HEAD;
                $trip->save();
                $this->audit->record('hr_travel_approved', $actor, 'hr_travel_request', $trip->id, null, ['step' => 'manager']);
                $this->notices->tripWaiting($trip, $head === null ? $this->access->hrPeople(about: $trip->user)->whereNotIn('id', [$trip->user_id, $actor->id])->values() : collect([$head]));

                return $trip;
            }

            if ($headStepToo) {
                $this->assertClassConfirmed($trip, $confirmsClass);
                $trip->fill(['head_approved_by' => $actor->id, 'head_approved_at' => now()]);
            }
        } else {
            $this->assertClassConfirmed($trip, $confirmsClass);
            $trip->fill(['head_approved_by' => $actor->id, 'head_approved_at' => now()]);
        }

        $trip->status = HrTravelRequest::APPROVED;
        $trip->save();

        $this->audit->record('hr_travel_approved', $actor, 'hr_travel_request', $trip->id, null, ['step' => $step === HrTravelRequest::WAITING_MANAGER ? 'manager' : 'head', 'class_above_entitlement' => $trip->class_above_entitlement]);
        $this->notices->tripDecided($trip, $actor, 'Your trip to '.$trip->city.' is approved', 'The travel desk books it next.');
        $this->notices->tripWaiting($trip, $this->access->hrPeople(about: $trip->user)->where('id', '!=', $trip->user_id)->values(), 'Trip to book: ');

        return $trip;
    }

    public function decline(HrTravelRequest $trip, User $actor, string $note): HrTravelRequest
    {
        $this->assertDecidable($trip, $actor);

        if ($trip->status === HrTravelRequest::WAITING_MANAGER) {
            $this->recordStandIn($trip, $actor);
        }

        $trip->update(['status' => HrTravelRequest::DECLINED, 'decided_by' => $actor->id, 'decision_note' => $note]);
        $this->audit->record('hr_travel_declined', $actor, 'hr_travel_request', $trip->id, null, ['user_id' => $trip->user_id]);
        $this->notices->tripDecided($trip, $actor, 'Your trip to '.$trip->city.' was declined', $note);

        return $trip;
    }

    /** The travel desk records the bookings and the advance paid. The traveller's HR only, never their own trip. */
    public function book(HrTravelRequest $trip, User $actor, ?string $flightReference, ?string $hotelReference, mixed $advancePaid): HrTravelRequest
    {
        if (! $this->isTheirHr($actor, $trip)) {
            throw new LeaveDenied('Only the travel desk books trips.');
        }

        if ($trip->user_id === $actor->id) {
            throw new LeaveDenied('Someone else on the travel desk books your own trip.');
        }

        if ($trip->status !== HrTravelRequest::APPROVED) {
            throw new LeaveDenied('Only an approved trip is booked.');
        }

        $advance = $advancePaid === null || $advancePaid === '' ? (float) $trip->advance_requested : (float) $advancePaid;

        $trip->update([
            'status' => HrTravelRequest::BOOKED,
            'flight_reference' => trim((string) $flightReference) ?: null,
            'hotel_reference' => trim((string) $hotelReference) ?: null,
            'advance_paid' => $advance > 0 ? number_format($advance, 2, '.', '') : null,
            'booked_by' => $actor->id,
            'booked_at' => now(),
        ]);

        $this->audit->record('hr_travel_booked', $actor, 'hr_travel_request', $trip->id, null, ['user_id' => $trip->user_id]);
        $this->notices->tripBooked($trip, $actor);

        return $trip;
    }

    /** Marks a booked trip as done once it has started: the person, or HR. Expenses are claimed against it next. */
    public function complete(HrTravelRequest $trip, User $actor): HrTravelRequest
    {
        if ($trip->user_id !== $actor->id && ! $this->isTheirHr($actor, $trip)) {
            throw new LeaveDenied('Only the person who travelled, or HR, closes a trip.');
        }

        if ($trip->status !== HrTravelRequest::BOOKED || $trip->starts_on->greaterThan(LeaveDesk::today())) {
            throw new LeaveDenied('Only a booked trip that has started can be marked as completed.');
        }

        $trip->update(['status' => HrTravelRequest::COMPLETED, 'completed_at' => now()]);
        $this->audit->record('hr_travel_completed', $actor, 'hr_travel_request', $trip->id);

        return $trip;
    }

    /** The person cancels their own trip until it is completed; their HR cancels it too. */
    public function cancel(HrTravelRequest $trip, User $actor): HrTravelRequest
    {
        if ($trip->user_id !== $actor->id && ! $this->isTheirHr($actor, $trip)) {
            throw new LeaveDenied('Only the person travelling, or HR, cancels a trip.');
        }

        if (! in_array($trip->status, [...HrTravelRequest::OPEN, HrTravelRequest::BOOKED], true)) {
            throw new LeaveDenied('This trip can no longer be cancelled.');
        }

        $trip->update(['status' => HrTravelRequest::CANCELLED, 'decided_by' => $actor->id]);
        $this->audit->record('hr_travel_cancelled', $actor, 'hr_travel_request', $trip->id);

        return $trip;
    }

    /**
     * Records that the actor approves or declines at the manager step in the manager's place, when they do (as the
     * manager's delegate, or after an escalation). HR standing in is HR's own right and is not recorded here.
     */
    private function recordStandIn(HrTravelRequest $trip, User $actor): void
    {
        $person = $trip->user;
        $via = $person === null || $person->reports_to_id === $actor->id ? null : $this->managerStep->standIn($actor, $person, ManagerStep::TRIP, $trip->id);

        if ($via !== null) {
            $this->managerStep->record(ManagerStep::TRIP, $trip->id, $actor, $via, $person->reports_to_id);
            $this->audit->record('hr_travel_stand_in', $actor, 'hr_travel_request', $trip->id, null, ['via' => $via, 'on_behalf_of' => $person->reports_to_id]);
        }
    }

    /**
     * The trips waiting for this person's decision: their direct reports' at the manager step (and those of a manager
     * who named them their delegate, and those escalated to them), their department's at the head step, and, for HR,
     * every one waiting among the people they look after. Never their own.
     *
     * @return Collection<int, HrTravelRequest>
     */
    public function waitingFor(User $actor): Collection
    {
        $query = HrTravelRequest::query()->where('user_id', '!=', $actor->id)
            ->whereIn('status', [HrTravelRequest::WAITING_MANAGER, HrTravelRequest::WAITING_HEAD]);
        $scope = $this->access->managed($actor);

        if (! $scope->isAll()) {
            $headed = Department::query()->active()->where('head_user_id', $actor->id)->pluck('id');
            $managers = $this->managerStep->managerIdsFor($actor);
            $escalated = $this->managerStep->escalatedIds($actor, ManagerStep::TRIP);

            $query->where(function (Builder $query) use ($headed, $scope, $managers, $escalated): void {
                $query->where(fn (Builder $q) => $q->where('status', HrTravelRequest::WAITING_MANAGER)->where(fn (Builder $mine) => $mine
                    ->whereHas('user', fn (Builder $u) => $u->whereIn('reports_to_id', $managers))
                    ->when($escalated !== [], fn (Builder $or) => $or->orWhereIn('id', $escalated))))
                    ->orWhere(fn (Builder $q) => $q->where('status', HrTravelRequest::WAITING_HEAD)->whereHas('user', fn (Builder $u) => $u->whereIn('department_id', $headed)));

                if (! $scope->isEmpty()) {
                    $query->orWhere(fn (Builder $q) => $scope->constrainByUser($q, 'user_id'));
                }
            });
        }

        return $query->with('user.employeeProfile', 'user.department', 'managerApprover:id,name')->orderBy('starts_on')->limit(100)->get()
            ->filter(fn (HrTravelRequest $trip): bool => $this->canDecide($actor, $trip))->values();
    }

    /** @return list<string> */
    public function classOptions(): array
    {
        return array_keys(HrTravelBand::CLASSES);
    }

    /** @return Collection<int, User> */
    private function managerStep(HrTravelRequest $trip): Collection
    {
        $manager = $trip->user?->reportsTo;

        return $manager !== null && $manager->is_active && $manager->id !== $trip->user_id
            ? $this->managerStep->withDelegates(collect([$manager]), $trip->user)
            : $this->access->hrPeople(about: $trip->user)->where('id', '!=', $trip->user_id)->values();
    }

    /** Does HR for the traveller. */
    private function isTheirHr(User $actor, HrTravelRequest $trip): bool
    {
        return $trip->user !== null && $this->access->managesPerson($actor, $trip->user);
    }

    private function assertDecidable(HrTravelRequest $trip, User $actor): void
    {
        if ($trip->user_id === $actor->id) {
            throw new LeaveDenied('Nobody approves their own trip.');
        }

        if (! in_array($trip->status, [HrTravelRequest::WAITING_MANAGER, HrTravelRequest::WAITING_HEAD], true)) {
            throw new LeaveDenied('This trip is not waiting for approval.');
        }

        if ($trip->status === HrTravelRequest::WAITING_HEAD && $trip->manager_approved_by === $actor->id) {
            throw new LeaveDenied('You approved this trip at the manager step. Someone else approves it next.');
        }

        if (! $this->canDecide($actor, $trip)) {
            throw new LeaveDenied('This trip waits for someone else.');
        }
    }

    private function assertClassConfirmed(HrTravelRequest $trip, bool $confirmsClass): void
    {
        if ($trip->class_above_entitlement && ! $confirmsClass) {
            throw new LeaveDenied('The class asked for is above the travel policy. Tick the box to approve it explicitly, or decline the trip.');
        }
    }
}
