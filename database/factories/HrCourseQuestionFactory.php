<?php

namespace Database\Factories;

use App\Models\HrCourse;
use App\Models\HrCourseQuestion;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrCourseQuestion> */
class HrCourseQuestionFactory extends Factory
{
    /** A question with one right answer, the second option. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'hr_course_id' => HrCourse::factory(),
            'position' => 1,
            'kind' => 'single',
            'prompt' => 'SAMPLE question '.fake()->unique()->numberBetween(1, 99999),
            'options' => ['SAMPLE wrong', 'SAMPLE right', 'SAMPLE other'],
            'correct' => [1],
        ];
    }
}
