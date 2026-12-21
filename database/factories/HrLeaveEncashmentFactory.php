<?php

namespace Database\Factories;

use App\Models\HrLeaveEncashment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrLeaveEncashment> */
class HrLeaveEncashmentFactory extends Factory
{
    /** Five days of annual leave waiting for approval. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'leave_type' => 'annual',
            'year' => (int) now()->format('Y'),
            'days' => '5.0',
            'daily_rate' => '100.00',
            'amount' => '500.00',
            'currency' => 'USD',
            'divisor' => 30,
            'status' => HrLeaveEncashment::PENDING,
        ];
    }
}
