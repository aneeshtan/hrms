<?php

namespace Database\Factories;

use App\Models\HrLoan;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrLoan> */
class HrLoanFactory extends Factory
{
    /** A loan of 1,000 in three instalments from March 2027, waiting for approval. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'kind' => 'loan',
            'currency' => 'USD',
            'amount' => '1000.00',
            'instalments' => 3,
            'starts_on' => '2027-03-01',
            'reason' => 'Car repair',
            'status' => HrLoan::PROPOSED,
        ];
    }

    public function approved(): static
    {
        return $this->state(['status' => HrLoan::ACTIVE, 'approved_at' => now()]);
    }
}
