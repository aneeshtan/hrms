<?php

namespace Database\Factories;

use App\Models\HrTravelRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrTravelRequest> */
class HrTravelRequestFactory extends Factory
{
    /** A two-night trip within the UAE, still a draft. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'purpose' => 'SAMPLE customer visit',
            'city' => 'Abu Dhabi',
            'country' => 'AE',
            'is_international' => false,
            'starts_on' => '2027-03-01',
            'ends_on' => '2027-03-03',
            'travel_class' => 'economy',
            'hotel_nights' => 2,
            'advance_currency' => 'USD',
            'status' => HrTravelRequest::DRAFT,
        ];
    }

    /** Booked by the travel desk. */
    public function booked(): static
    {
        return $this->state(['status' => HrTravelRequest::BOOKED, 'booked_at' => now(), 'submitted_at' => now()]);
    }

    /** Back from the trip. */
    public function completed(): static
    {
        return $this->state(['status' => HrTravelRequest::COMPLETED, 'submitted_at' => now(), 'completed_at' => now()]);
    }
}
