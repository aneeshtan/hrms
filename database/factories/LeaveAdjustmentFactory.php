<?php

namespace Database\Factories;

use App\Hr\LeaveType;
use App\Models\LeaveAdjustment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LeaveAdjustment> */
class LeaveAdjustmentFactory extends Factory
{
    /** Two days of annual leave added by hand for this year. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'year' => (int) now()->year,
            'type' => LeaveType::Annual,
            'kind' => LeaveAdjustment::KIND_MANUAL,
            'days' => 2,
            'note' => 'SAMPLE adjustment',
        ];
    }
}
