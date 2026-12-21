<?php

namespace App\Models;

use Database\Factories\HrGradeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A grade people are placed on. It sets what follows from seniority: the notice period, the annual leave and the
 * bonus, unless a person's own file says otherwise.
 *
 * @property string $code
 * @property string $name
 * @property int|null $position_class_from
 * @property int|null $position_class_to
 * @property string|null $band
 * @property string|null $career_level
 * @property int $notice_months
 * @property float|null $annual_leave_days
 * @property float|null $bonus_months
 * @property int $sort_order
 * @property bool $is_active
 */
class HrGrade extends Model
{
    /** @use HasFactory<HrGradeFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['notice_months' => 1, 'sort_order' => 0, 'is_active' => true];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'position_class_from' => 'integer',
            'position_class_to' => 'integer',
            'notice_months' => 'integer',
            'annual_leave_days' => 'float',
            'bonus_months' => 'float',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<EmployeeProfile, $this> */
    public function employeeProfiles(): HasMany
    {
        return $this->hasMany(EmployeeProfile::class, 'grade_id');
    }
}
