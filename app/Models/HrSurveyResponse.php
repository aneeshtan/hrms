<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One person's answers to a survey. It has no user column and only a date. A response to an anonymous survey has no
 * invitation either, so nothing leads back to the person.
 *
 * @property int $id
 * @property int $survey_id
 * @property int|null $invitation_id
 * @property CarbonImmutable $responded_on
 */
class HrSurveyResponse extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['survey_id' => 'integer', 'invitation_id' => 'integer', 'responded_on' => 'immutable_date'];
    }

    /** @return BelongsTo<HrSurvey, $this> */
    public function survey(): BelongsTo
    {
        return $this->belongsTo(HrSurvey::class, 'survey_id');
    }

    /** @return BelongsTo<HrSurveyInvitation, $this> */
    public function invitation(): BelongsTo
    {
        return $this->belongsTo(HrSurveyInvitation::class, 'invitation_id');
    }

    /** @return HasMany<HrSurveyAnswer, $this> */
    public function answers(): HasMany
    {
        return $this->hasMany(HrSurveyAnswer::class, 'response_id');
    }
}
