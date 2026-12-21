<?php

namespace App\Models;

use Database\Factories\HrCourseQuestionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A quiz question. `options` are the choices in the order HR wrote them; `correct` holds the positions (from 0) of the
 * right ones. The right answers never leave the server: they are read only when an attempt is graded.
 *
 * @property int $hr_course_id
 * @property int $position
 * @property string $kind
 * @property string $prompt
 * @property list<string> $options
 * @property list<int> $correct
 */
class HrCourseQuestion extends Model
{
    /** @use HasFactory<HrCourseQuestionFactory> */
    use HasFactory;

    public const KINDS = ['single' => 'One right answer', 'multiple' => 'Several right answers', 'true_false' => 'True or false'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'hr_course_id' => 'integer',
            'position' => 'integer',
            'options' => 'array',
            'correct' => 'array',
        ];
    }

    /** @return BelongsTo<HrCourse, $this> */
    public function course(): BelongsTo
    {
        return $this->belongsTo(HrCourse::class, 'hr_course_id');
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }
}
