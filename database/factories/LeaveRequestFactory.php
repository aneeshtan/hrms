<?php

namespace Database\Factories;

use App\Hr\LeaveStatus;
use App\Hr\LeaveType;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LeaveRequest> */
class LeaveRequestFactory extends Factory
{
    /** One day of annual leave next week, waiting for a decision. @return array<string, mixed> */
    public function definition(): array
    {
        $day = now()->addWeek()->toDateString();

        return [
            'user_id' => User::factory(),
            'type' => LeaveType::Annual,
            'starts_on' => $day,
            'ends_on' => $day,
            'half_day' => false,
            'days' => 1,
            'reason' => 'SAMPLE reason',
            'status' => LeaveStatus::Pending,
        ];
    }

    public function approved(): static
    {
        return $this->state(['status' => LeaveStatus::Approved, 'decided_at' => now()]);
    }
}
