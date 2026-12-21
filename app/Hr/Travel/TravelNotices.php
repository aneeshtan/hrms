<?php

namespace App\Hr\Travel;

use App\Models\HrExpenseClaim;
use App\Models\HrTravelRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use Illuminate\Support\Collection;

/** The bell notices of Travel & expenses: something waiting for someone, a decision, a booking. */
final class TravelNotices
{
    /** @param  Collection<int, User>  $people */
    public function tripWaiting(HrTravelRequest $trip, Collection $people, string $prefix = 'Trip to approve: '): void
    {
        $name = $trip->user?->name ?? 'Someone';

        foreach ($people as $person) {
            $person->notify(new HrNotice(
                HrNotice::TRAVEL_WAITING,
                $prefix.$name.' to '.$trip->city,
                $trip->starts_on->format('j M Y').' to '.$trip->ends_on->format('j M Y').'. '.$trip->purpose.($trip->is_urgent ? ' Asked for late: urgent.' : ''),
                route('hr.travel.index').'#to-approve',
            ));
        }
    }

    public function tripDecided(HrTravelRequest $trip, User $actor, string $title, string $body): void
    {
        if ($trip->user_id !== $actor->id) {
            $trip->user?->notify(new HrNotice(HrNotice::TRAVEL_DECIDED, $title, $body, route('hr.travel.index').'#my-trips'));
        }
    }

    public function tripBooked(HrTravelRequest $trip, User $actor): void
    {
        if ($trip->user_id !== $actor->id) {
            $trip->user?->notify(new HrNotice(
                HrNotice::TRAVEL_BOOKED,
                'Your trip to '.$trip->city.' is booked',
                trim(($trip->flight_reference ? 'Flight: '.$trip->flight_reference.'. ' : '').($trip->hotel_reference ? 'Hotel: '.$trip->hotel_reference.'.' : '')) ?: 'The details are on Travel & expenses.',
                route('hr.travel.index').'#my-trips',
            ));
        }
    }

    /** @param  Collection<int, User>  $people */
    public function claimWaiting(HrExpenseClaim $claim, Collection $people): void
    {
        foreach ($people as $person) {
            $person->notify(new HrNotice(
                HrNotice::TRAVEL_WAITING,
                'Expense claim to approve: '.($claim->user?->name ?? 'someone'),
                $claim->title.($claim->is_late ? '. Submitted late.' : ''),
                route('hr.travel.claims.show', $claim),
            ));
        }
    }

    public function claimDecided(HrExpenseClaim $claim, User $actor, string $title, string $body): void
    {
        if ($claim->user_id !== $actor->id) {
            $claim->user?->notify(new HrNotice(HrNotice::TRAVEL_DECIDED, $title, $body, route('hr.travel.claims.show', $claim)));
        }
    }
}
