<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A step a person marked done within one enrolment.
 *
 * @property int $hr_course_enrolment_id
 * @property int $hr_course_step_id
 * @property CarbonImmutable $done_at
 */
class HrCourseStepProgress extends Model
{
    protected $table = 'hr_course_step_progress';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'hr_course_enrolment_id' => 'integer',
            'hr_course_step_id' => 'integer',
            'done_at' => 'immutable_datetime',
        ];
    }
}
