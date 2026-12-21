<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One go at a course's quiz. The questions are shuffled when it starts and kept in that order; the answers given,
 * the score and whether it passed are stored when it is handed in, graded on the server.
 *
 * @property int $hr_course_enrolment_id
 * @property int $hr_course_id
 * @property int $user_id
 * @property list<int> $question_order
 * @property array<string, list<int>>|null $answers
 * @property int|null $score_percent
 * @property bool|null $passed
 * @property CarbonImmutable|null $submitted_at
 */
class HrCourseAttempt extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'hr_course_enrolment_id' => 'integer',
            'hr_course_id' => 'integer',
            'user_id' => 'integer',
            'question_order' => 'array',
            'answers' => 'array',
            'score_percent' => 'integer',
            'passed' => 'boolean',
            'submitted_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<HrCourseEnrolment, $this> */
    public function enrolment(): BelongsTo
    {
        return $this->belongsTo(HrCourseEnrolment::class, 'hr_course_enrolment_id');
    }

    /** @return BelongsTo<HrCourse, $this> */
    public function course(): BelongsTo
    {
        return $this->belongsTo(HrCourse::class, 'hr_course_id');
    }

    public function isSubmitted(): bool
    {
        return $this->submitted_at !== null;
    }
}
