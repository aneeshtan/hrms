<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrCourseEnrolmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A person taking a course, once. Assigned (mandatory, Day-1, renewal) or chosen from the catalogue. Done when
 * `completed_at` is set, which also gives it a certificate code. A renewal starts a new enrolment.
 *
 * @property int $hr_course_id
 * @property int $user_id
 * @property string $source
 * @property CarbonImmutable $assigned_on
 * @property CarbonImmutable|null $due_on
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $completed_at
 * @property string|null $certificate_code
 * @property CarbonImmutable|null $last_reminded_on
 */
class HrCourseEnrolment extends Model
{
    /** @use HasFactory<HrCourseEnrolmentFactory> */
    use HasFactory;

    public const SOURCES = ['mandatory' => 'Mandatory', 'day_one' => 'First week', 'renewal' => 'Renewal', 'self' => 'Chosen'];

    public const STATE_LABELS = ['done' => 'Done', 'overdue' => 'Overdue', 'in_progress' => 'In progress', 'assigned' => 'Not started'];

    public const STATE_PILLS = ['done' => 'pill-green', 'overdue' => 'pill-red', 'in_progress' => 'pill-blue', 'assigned' => 'pill-amber'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'hr_course_id' => 'integer',
            'user_id' => 'integer',
            'assigned_on' => 'immutable_date',
            'due_on' => 'immutable_date',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'last_reminded_on' => 'immutable_date',
        ];
    }

    /** @return BelongsTo<HrCourse, $this> */
    public function course(): BelongsTo
    {
        return $this->belongsTo(HrCourse::class, 'hr_course_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<HrCourseStepProgress, $this> */
    public function progress(): HasMany
    {
        return $this->hasMany(HrCourseStepProgress::class);
    }

    /** @return HasMany<HrCourseAttempt, $this> */
    public function attempts(): HasMany
    {
        return $this->hasMany(HrCourseAttempt::class)->orderBy('id');
    }

    public function isDone(): bool
    {
        return $this->completed_at !== null;
    }

    public function isOverdue(CarbonImmutable $today): bool
    {
        return ! $this->isDone() && $this->due_on !== null && $this->due_on->lt($today);
    }

    /** done, overdue, in_progress or assigned. */
    public function state(CarbonImmutable $today): string
    {
        return match (true) {
            $this->isDone() => 'done',
            $this->isOverdue($today) => 'overdue',
            $this->started_at !== null => 'in_progress',
            default => 'assigned',
        };
    }
}
