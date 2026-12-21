<?php

namespace Database\Factories;

use App\Models\HrCompany;
use App\Models\HrPayComponent;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrPayComponent> */
class HrPayComponentFactory extends Factory
{
    /** A fixed monthly allowance kept on each person. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => HrCompany::factory(),
            'code' => 'ALW'.fake()->unique()->numberBetween(1, 99999),
            'name' => 'Allowance',
            'kind' => HrPayComponent::EARNING,
            'method' => HrPayComponent::FIXED,
            'rate' => null,
            'recurrence' => HrPayComponent::RECURRING,
            'wps_part' => HrPayComponent::WPS_FIXED,
            'system_key' => null,
            'sort_order' => 50,
            'is_active' => true,
        ];
    }
}
