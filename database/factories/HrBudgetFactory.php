<?php

namespace Database\Factories;

use App\Models\HrBudget;
use App\Models\HrCompany;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrBudget> */
class HrBudgetFactory extends Factory
{
    /** @return array<string, mixed> A company-wide budget for 2027: ten people, 600,000 a year in USD. */
    public function definition(): array
    {
        return [
            'year' => 2027,
            'company_id' => HrCompany::factory(),
            'cost_centre_id' => null,
            'headcount' => 10,
            'annual_cost' => '600000.00',
            'currency' => 'USD',
        ];
    }
}
