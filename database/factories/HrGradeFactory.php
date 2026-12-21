<?php

namespace Database\Factories;

use App\Models\HrGrade;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrGrade> */
class HrGradeFactory extends Factory
{
    /** A grade with one month's notice and no leave figure of its own. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'code' => 'S'.fake()->unique()->numberBetween(1, 99999),
            'name' => 'SAMPLE grade',
            'notice_months' => 1,
            'sort_order' => 0,
            'is_active' => true,
        ];
    }
}
