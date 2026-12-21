<?php

namespace Database\Factories;

use App\Models\HrCostCentre;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrCostCentre> */
class HrCostCentreFactory extends Factory
{
    /** A cost centre shared by the group. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'code' => 'CC'.fake()->unique()->numberBetween(1, 99999),
            'name' => 'SAMPLE cost centre',
            'is_active' => true,
        ];
    }
}
