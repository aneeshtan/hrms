<?php

namespace Database\Factories;

use App\Models\HrClockPunch;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrClockPunch> */
class HrClockPunchFactory extends Factory
{
    /** A clock-in inside the boundary at nine this morning. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'punched_at' => now()->startOfDay()->addHours(5),
            'work_date' => now()->toDateString(),
            'local_time' => '09:00:00',
            'direction' => HrClockPunch::IN,
            'latitude' => '25.204849',
            'longitude' => '55.270783',
            'accuracy_m' => 20,
            'distance_m' => 0,
            'inside' => true,
            'anywhere' => false,
            'source' => HrClockPunch::MOBILE,
        ];
    }
}
