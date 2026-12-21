<?php

namespace Database\Factories;

use App\Models\HrCourse;
use App\Models\HrCourseStep;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrCourseStep> */
class HrCourseStepFactory extends Factory
{
    /** A text page. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'hr_course_id' => HrCourse::factory(),
            'position' => 1,
            'kind' => 'text',
            'title' => 'SAMPLE step',
            'body' => 'SAMPLE text',
        ];
    }
}
