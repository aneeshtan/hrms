<?php

namespace Database\Factories;

use App\Models\HrHoliday;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrHoliday> */
class HrHolidayFactory extends Factory
{
    /** A confirmed holiday in the UAE. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'country' => 'AE',
            'date' => fake()->unique()->dateTimeBetween('+1 month', '+2 years')->format('Y-m-d'),
            'name' => 'SAMPLE holiday',
            'status' => HrHoliday::CONFIRMED,
        ];
    }

    public function draft(): static
    {
        return $this->state(['status' => HrHoliday::DRAFT]);
    }
}
