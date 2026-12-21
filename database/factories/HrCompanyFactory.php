<?php

namespace Database\Factories;

use App\Models\HrCompany;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrCompany> */
class HrCompanyFactory extends Factory
{
    /** A confirmed company in the UAE. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => 'SAMPLE Company '.fake()->unique()->numberBetween(1, 99999),
            'kind' => 'company',
            'country' => 'AE',
            'currency' => 'USD',
            'work_pattern' => 'mon_fri',
            'leave_counting' => 'working',
            'employee_no_next' => 1,
            'status' => HrCompany::CONFIRMED,
            'is_active' => true,
        ];
    }

    /** A branch of the given company. */
    public function branchOf(HrCompany $company): static
    {
        return $this->state(['kind' => 'branch', 'parent_id' => $company->id, 'country' => $company->country, 'currency' => $company->currency]);
    }

    public function draft(): static
    {
        return $this->state(['status' => HrCompany::DRAFT]);
    }
}
