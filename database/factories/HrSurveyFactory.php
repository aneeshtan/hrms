<?php

namespace Database\Factories;

use App\Models\HrSurvey;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrSurvey> */
class HrSurveyFactory extends Factory
{
    /** A named pulse survey with no questions yet. @return array<string, mixed> */
    public function definition(): array
    {
        return ['title' => 'SAMPLE pulse survey', 'kind' => 'pulse', 'is_anonymous' => false];
    }

    public function anonymous(): static
    {
        return $this->state(['is_anonymous' => true]);
    }
}
