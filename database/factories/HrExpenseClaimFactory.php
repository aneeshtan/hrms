<?php

namespace Database\Factories;

use App\Models\HrExpenseClaim;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrExpenseClaim> */
class HrExpenseClaimFactory extends Factory
{
    /** A standalone claim still being written. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'title' => 'SAMPLE expenses',
            'status' => HrExpenseClaim::DRAFT,
        ];
    }
}
