<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A survey sent to one person, once per `send_key`. `answered` is the only trace that the person answered: it has no
 * time, so it cannot be matched to an anonymous response.
 *
 * @property int $id
 * @property int $survey_id
 * @property int $user_id
 * @property int|null $about_user_id
 * @property string $send_key
 * @property CarbonImmutable $sent_on
 * @property CarbonImmutable|null $closes_on
 * @property bool $answered
 */
class HrSurveyInvitation extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'survey_id' => 'integer',
            'user_id' => 'integer',
            'about_user_id' => 'integer',
            'sent_on' => 'immutable_date',
            'closes_on' => 'immutable_date',
            'answered' => 'boolean',
        ];
    }

    /** @return BelongsTo<HrSurvey, $this> */
    public function survey(): BelongsTo
    {
        return $this->belongsTo(HrSurvey::class, 'survey_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> The new joiner a buddy or manager is asked about. */
    public function about(): BelongsTo
    {
        return $this->belongsTo(User::class, 'about_user_id');
    }

    public function isOpen(CarbonImmutable $today): bool
    {
        return ! $this->answered && ($this->closes_on === null || $this->closes_on->gte($today));
    }
}
