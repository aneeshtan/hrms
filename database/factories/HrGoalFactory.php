<?php

namespace Database\Factories;

use App\Models\HrAppraisal;
use App\Models\HrGoal;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrGoal> */
class HrGoalFactory extends Factory
{
    /** A goal worth half of the goals. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'appraisal_id' => HrAppraisal::factory(),
            'title' => 'SAMPLE goal '.fake()->unique()->numberBetween(1, 99999),
            'measure' => 'SAMPLE measure',
            'weight' => 50,
        ];
    }
}
