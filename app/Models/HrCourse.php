<?php

namespace App\Models;

use App\Models\Concerns\LimitsGrades;
use Database\Factories\HrCourseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A course HR builds from steps and, optionally, a quiz. Staff see it only once published. The audience is everyone
 * unless a department, country, company or grades are set, and a person must match each one set. A mandatory course is
 * assigned to its whole audience; a Day-1 course to each new joiner in their first week.
 *
 * @property string $title
 * @property string|null $summary
 * @property int|null $estimated_minutes
 * @property bool $mandatory
 * @property bool $day_one
 * @property bool $any_order
 * @property int|null $department_id
 * @property string|null $country_code
 * @property int|null $company_id
 * @property string $status
 * @property int|null $renew_months
 * @property int $pass_mark
 * @property int|null $max_attempts
 */
class HrCourse extends Model
{
    /** @use HasFactory<HrCourseFactory> */
    use HasFactory, LimitsGrades;

    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'estimated_minutes' => 'integer',
            'mandatory' => 'boolean',
            'day_one' => 'boolean',
            'any_order' => 'boolean',
            'department_id' => 'integer',
            'company_id' => 'integer',
            'renew_months' => 'integer',
            'pass_mark' => 'integer',
            'max_attempts' => 'integer',
        ];
    }

    /** @return HasMany<HrCourseStep, $this> */
    public function steps(): HasMany
    {
        return $this->hasMany(HrCourseStep::class)->orderBy('position')->orderBy('id');
    }

    /** @return HasMany<HrCourseQuestion, $this> */
    public function questions(): HasMany
    {
        return $this->hasMany(HrCourseQuestion::class)->orderBy('position')->orderBy('id');
    }

    /** @return HasMany<HrCourseEnrolment, $this> */
    public function enrolments(): HasMany
    {
        return $this->hasMany(HrCourseEnrolment::class);
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function isPublished(): bool
    {
        return $this->status === self::PUBLISHED;
    }

    /** Assigned rather than chosen: mandatory for everyone it is for, or a Day-1 course. */
    public function isAssigned(): bool
    {
        return $this->mandatory || $this->day_one;
    }

    public function forEveryone(): bool
    {
        return $this->department_id === null && $this->country_code === null && $this->company_id === null && ! $this->limitsGrades();
    }
}
