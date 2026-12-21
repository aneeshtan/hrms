<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An interview of an application, with one evaluation for each interviewer on it.
 *
 * @property int $application_id
 * @property CarbonImmutable $scheduled_at
 * @property string $mode
 * @property string|null $location
 * @property int|null $created_by
 */
class HrInterview extends Model
{
    public const MODES = ['in_person' => 'In person', 'video' => 'Video', 'phone' => 'Phone'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'application_id' => 'integer',
            'scheduled_at' => 'immutable_datetime',
            'created_by' => 'integer',
        ];
    }

    public function modeLabel(): string
    {
        return self::MODES[$this->mode] ?? $this->mode;
    }

    /** @return BelongsTo<HrApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(HrApplication::class, 'application_id');
    }

    /** @return HasMany<HrInterviewEvaluation, $this> */
    public function evaluations(): HasMany
    {
        return $this->hasMany(HrInterviewEvaluation::class, 'interview_id')->orderBy('id');
    }
}
