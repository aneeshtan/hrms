<?php

namespace Database\Factories;

use App\Models\HrRosterPattern;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrRosterPattern> */
class HrRosterPatternFactory extends Factory
{
    /** A published week that follows the company on every day. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'starts_on' => now()->startOfWeek()->toDateString(),
            'week' => array_fill_keys(['1', '2', '3', '4', '5', '6', '7'], null),
            'published_at' => now(),
        ];
    }
}
