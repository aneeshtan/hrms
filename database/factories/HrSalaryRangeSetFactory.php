<?php

namespace Database\Factories;

use App\Models\HrSalaryRangeSet;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrSalaryRangeSet> */
class HrSalaryRangeSetFactory extends Factory
{
    /** A draft range set from the start of 2027. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => 'SAMPLE ranges',
            'effective_on' => '2027-01-01',
            'status' => HrSalaryRangeSet::DRAFT,
        ];
    }

    /** A set someone has already approved. */
    public function approved(): static
    {
        return $this->state(['status' => HrSalaryRangeSet::APPROVED, 'approved_at' => now()]);
    }
}
