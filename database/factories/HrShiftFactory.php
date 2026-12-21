<?php

namespace Database\Factories;

use App\Models\HrCompany;
use App\Models\HrShift;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrShift> */
class HrShiftFactory extends Factory
{
    /** A morning shift of a new company. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => HrCompany::factory(),
            'name' => 'Morning',
            'starts_at' => '07:00',
            'ends_at' => '15:00',
            'break_minutes' => 30,
            'grace_minutes' => 10,
            'colour' => 'blue',
            'is_active' => true,
        ];
    }

    /** A night shift that ends the next morning. */
    public function night(): static
    {
        return $this->state(['name' => 'Night', 'starts_at' => '22:00', 'ends_at' => '06:00', 'colour' => 'purple']);
    }
}
