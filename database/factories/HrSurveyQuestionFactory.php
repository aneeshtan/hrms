<?php

namespace Database\Factories;

use App\Models\HrSurvey;
use App\Models\HrSurveyQuestion;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrSurveyQuestion> */
class HrSurveyQuestionFactory extends Factory
{
    /** A required 1 to 5 rating. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'survey_id' => HrSurvey::factory(),
            'position' => 1,
            'type' => HrSurveyQuestion::RATING,
            'label' => 'SAMPLE How was your week?',
            'is_required' => true,
        ];
    }

    public function text(): static
    {
        return $this->state(['type' => HrSurveyQuestion::TEXT, 'label' => 'SAMPLE Anything to add?', 'is_required' => false]);
    }
}
