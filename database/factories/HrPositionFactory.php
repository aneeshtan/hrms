<?php

namespace Database\Factories;

use App\Models\HrCompany;
use App\Models\HrPosition;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrPosition> */
class HrPositionFactory extends Factory
{
    /** An open position for one person in a new company. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'title' => 'SAMPLE Position '.fake()->unique()->numberBetween(1, 99999),
            'company_id' => HrCompany::factory(),
            'headcount' => 1,
            'status' => HrPosition::OPEN,
        ];
    }

    public function in(HrCompany $company): static
    {
        return $this->state(['company_id' => $company->id]);
    }

    public function frozen(): static
    {
        return $this->state(['status' => HrPosition::FROZEN]);
    }
}
