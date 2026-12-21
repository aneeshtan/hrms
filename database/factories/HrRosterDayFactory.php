<?php

namespace Database\Factories;

use App\Models\HrRosterDay;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrRosterDay> */
class HrRosterDayFactory extends Factory
{
    /** A published day off today. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'work_date' => now()->toDateString(),
            'draft' => null,
            'published' => HrRosterDay::OFF,
            'published_at' => now(),
        ];
    }
}
