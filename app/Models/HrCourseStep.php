<?php

namespace App\Models;

use Database\Factories\HrCourseStepFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One step of a course: a slide deck (a PDF in the private document store), a text page, or a link to a video.
 *
 * @property int $hr_course_id
 * @property int $position
 * @property string $kind
 * @property string $title
 * @property string|null $body
 * @property string|null $video_url
 * @property string|null $document_id
 */
class HrCourseStep extends Model
{
    /** @use HasFactory<HrCourseStepFactory> */
    use HasFactory;

    public const KINDS = ['slides' => 'Slides (PDF)', 'text' => 'Text page', 'video' => 'Video link'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'hr_course_id' => 'integer',
            'position' => 'integer',
        ];
    }

    /** @return BelongsTo<HrCourse, $this> */
    public function course(): BelongsTo
    {
        return $this->belongsTo(HrCourse::class, 'hr_course_id');
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }
}
