<?php

namespace Database\Factories;

use App\Models\HrSalaryRange;
use App\Models\HrSalaryRangeSet;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrSalaryRange> */
class HrSalaryRangeFactory extends Factory
{
    /** A group-wide range of 3,000 to 5,000 a month around 4,000. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'range_set_id' => HrSalaryRangeSet::factory(),
            'currency' => 'USD',
            'min_monthly' => '3000.00',
            'mid_monthly' => '4000.00',
            'max_monthly' => '5000.00',
        ];
    }
}
