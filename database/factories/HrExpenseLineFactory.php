<?php

namespace Database\Factories;

use App\Models\HrExpenseClaim;
use App\Models\HrExpenseLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrExpenseLine> */
class HrExpenseLineFactory extends Factory
{
    /** A taxi fare in US dollars. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'hr_expense_claim_id' => HrExpenseClaim::factory(),
            'spent_on' => '2027-03-02',
            'category' => 'taxi',
            'description' => 'SAMPLE taxi',
            'amount' => '25.00',
            'currency' => 'USD',
        ];
    }
}
