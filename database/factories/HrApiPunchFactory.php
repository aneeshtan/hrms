<?php

namespace Database\Factories;

use App\Models\HrApiClient;
use App\Models\HrApiPunch;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrApiPunch> */
class HrApiPunchFactory extends Factory
{
    /** A clock-in at nine this morning. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'client_id' => HrApiClient::factory(),
            'external_id' => 'SAMPLE-'.fake()->unique()->numberBetween(1, 999999),
            'user_id' => User::factory(),
            'punched_at' => now()->startOfDay()->addHours(9),
            'work_date' => now()->toDateString(),
            'local_time' => '09:00:00',
            'direction' => HrApiPunch::IN,
        ];
    }
}
