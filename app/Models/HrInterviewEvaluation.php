<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One interviewer's evaluation of an interview: a rating from 1 to 5 for each criterion, a recommendation and
 * comments. The comments are about a person, so they are encrypted.
 *
 * @property int $interview_id
 * @property int $user_id
 * @property array<string, int>|null $ratings
 * @property string|null $recommendation
 * @property string|null $comments
 * @property CarbonImmutable|null $submitted_at
 */
class HrInterviewEvaluation extends Model
{
    public const RECOMMENDATIONS = ['hire' => 'Hire', 'maybe' => 'Maybe', 'no' => 'Do not hire'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'interview_id' => 'integer',
            'user_id' => 'integer',
            'ratings' => 'array',
            'comments' => Vaulted::class,
            'submitted_at' => 'immutable_datetime',
        ];
    }

    /** The average of this evaluation's ratings, or null before it is submitted. */
    public function average(): ?float
    {
        $ratings = array_values(array_filter(array_map('intval', (array) ($this->ratings ?? [])), fn (int $rating): bool => $rating >= 1 && $rating <= 5));

        return $this->submitted_at === null || $ratings === [] ? null : round(array_sum($ratings) / count($ratings), 2);
    }

    /** @return BelongsTo<HrInterview, $this> */
    public function interview(): BelongsTo
    {
        return $this->belongsTo(HrInterview::class, 'interview_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
