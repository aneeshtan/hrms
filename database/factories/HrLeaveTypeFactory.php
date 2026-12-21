<?php

namespace Database\Factories;

use App\Models\HrLeaveType;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrLeaveType> */
class HrLeaveTypeFactory extends Factory
{
    /** A confirmed kind of leave for everyone, with no allowance and no limits. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'key' => 'sample_'.fake()->unique()->numberBetween(1, 99999),
            'label' => 'SAMPLE leave',
            'country' => null,
            'company_id' => null,
            'counting' => 'inherit',
            'paid' => 'full',
            'needs_balance' => false,
            'needs_attachment' => false,
            'half_day_allowed' => true,
            'status' => HrLeaveType::CONFIRMED,
            'is_active' => true,
        ];
    }

    public function draft(): static
    {
        return $this->state(['status' => HrLeaveType::DRAFT]);
    }

    public function forCountry(string $country): static
    {
        return $this->state(['country' => strtoupper($country)]);
    }
}
