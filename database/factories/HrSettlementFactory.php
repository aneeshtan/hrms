<?php

namespace Database\Factories;

use App\Models\HrSeparation;
use App\Models\HrSettlement;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrSettlement> */
class HrSettlementFactory extends Factory
{
    /** An empty draft settlement in USD. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'hr_separation_id' => HrSeparation::factory()->accepted(),
            'user_id' => fn (array $attributes) => HrSeparation::query()->findOrFail($attributes['hr_separation_id'])->user_id,
            'status' => HrSettlement::DRAFT,
            'country' => 'default',
            'currency' => 'USD',
            'joined_on' => '2025-01-01',
            'left_on' => '2027-03-02',
            'service_years' => 2.1671,
            'basic' => '3000.00',
            'gross' => '4000.00',
            'lines' => '[]',
            'total_earnings' => '0.00',
            'total_deductions' => '0.00',
            'net' => '0.00',
        ];
    }
}
