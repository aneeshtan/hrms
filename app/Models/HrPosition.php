<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrPositionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A budgeted seat in a company or branch: a title, a department and grade, the position it reports to, and how many
 * people it is budgeted for. HR sets it open, frozen or closed; an open position with every seat taken shows as
 * filled. The people who fill it are those whose file names it (App\Hr\Org\Positions).
 *
 * @property int $id
 * @property string $title
 * @property int $company_id
 * @property int|null $department_id
 * @property int|null $grade_id
 * @property int|null $reports_to_position_id
 * @property int $headcount
 * @property string $status
 * @property CarbonImmutable|null $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property int|null $created_by
 */
class HrPosition extends Model
{
    /** @use HasFactory<HrPositionFactory> */
    use HasFactory;

    public const OPEN = 'open';

    public const FILLED = 'filled';

    public const FROZEN = 'frozen';

    public const CLOSED = 'closed';

    /** What HR sets. "Filled" is not set: an open position shows as filled when every seat is taken. */
    public const STATUSES = [self::OPEN => 'Open', self::FROZEN => 'Frozen', self::CLOSED => 'Closed'];

    /** Every status shown, the worked-out "Filled" included. */
    public const SHOWN_STATUSES = [self::OPEN => 'Open', self::FILLED => 'Filled', self::FROZEN => 'Frozen', self::CLOSED => 'Closed'];

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::OPEN, 'headcount' => 1];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'department_id' => 'integer',
            'grade_id' => 'integer',
            'reports_to_position_id' => 'integer',
            'headcount' => 'integer',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'created_by' => 'integer',
        ];
    }

    /** Takes new people: open, and in force on the day. */
    public function takesPeople(CarbonImmutable $today): bool
    {
        return $this->status === self::OPEN
            && ($this->starts_on === null || $this->starts_on->lessThanOrEqualTo($today))
            && ($this->ends_on === null || $this->ends_on->greaterThanOrEqualTo($today));
    }

    /** @return BelongsTo<HrCompany, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(HrCompany::class, 'company_id');
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    /** @return BelongsTo<HrGrade, $this> */
    public function grade(): BelongsTo
    {
        return $this->belongsTo(HrGrade::class, 'grade_id');
    }

    /** @return BelongsTo<HrPosition, $this> */
    public function reportsTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reports_to_position_id');
    }

    /** @return HasMany<EmployeeProfile, $this> Everyone whose file names it, leavers included. */
    public function profiles(): HasMany
    {
        return $this->hasMany(EmployeeProfile::class, 'position_id');
    }
}
