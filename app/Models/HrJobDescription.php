<?php

namespace App\Models;

use Database\Factories\HrJobDescriptionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A job description of the library, scored by the points method: a score per factor, their total, and the grade the
 * points suggest.
 *
 * @property string $title
 * @property int|null $department_id
 * @property int|null $suggested_grade_id
 * @property string|null $body
 * @property array<string, int>|null $scores
 * @property int $points
 * @property int|null $created_by
 */
class HrJobDescription extends Model
{
    /** @use HasFactory<HrJobDescriptionFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'department_id' => 'integer',
            'suggested_grade_id' => 'integer',
            'scores' => 'array',
            'points' => 'integer',
            'created_by' => 'integer',
        ];
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<HrGrade, $this> */
    public function suggestedGrade(): BelongsTo
    {
        return $this->belongsTo(HrGrade::class, 'suggested_grade_id');
    }
}
