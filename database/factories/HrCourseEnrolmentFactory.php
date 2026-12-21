<?php

namespace Database\Factories;

use App\Models\HrCourse;
use App\Models\HrCourseEnrolment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrCourseEnrolment> */
class HrCourseEnrolmentFactory extends Factory
{
    /** A mandatory course just assigned, due in 30 days. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'hr_course_id' => HrCourse::factory(),
            'user_id' => User::factory(),
            'source' => 'mandatory',
            'assigned_on' => now()->toDateString(),
            'due_on' => now()->addDays(30)->toDateString(),
        ];
    }
}
