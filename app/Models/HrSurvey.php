<?php

namespace App\Models;

use Database\Factories\HrSurveyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A survey HR defines: its questions, whether answers are anonymous, and for an onboarding survey the day after
 * joining it is sent on.
 *
 * @property int $id
 * @property string $title
 * @property string|null $intro
 * @property string $kind
 * @property bool $is_anonymous
 * @property int|null $send_day
 */
class HrSurvey extends Model
{
    /** @use HasFactory<HrSurveyFactory> */
    use HasFactory;

    public const JOINER = 'onboarding_joiner';

    public const BUDDY = 'onboarding_buddy';

    public const MANAGER = 'onboarding_manager';

    public const EXIT = 'exit';

    /** The kinds HR picks from. The suggestion box is not a survey: it is always open on the Surveys page. */
    public const KINDS = [
        self::JOINER => 'New joiner',
        self::BUDDY => 'Buddy of a new joiner',
        self::MANAGER => 'Manager of a new joiner',
        self::EXIT => 'Exit',
        'pulse' => 'Pulse',
        'custom' => 'Other',
    ];

    /** The kinds the daily command sends by itself, a set number of days after a person joined. */
    public const ONBOARDING_KINDS = [self::JOINER, self::BUDDY, self::MANAGER];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_anonymous' => 'boolean', 'send_day' => 'integer'];
    }

    /** @return HasMany<HrSurveyQuestion, $this> */
    public function questions(): HasMany
    {
        return $this->hasMany(HrSurveyQuestion::class, 'survey_id')->orderBy('position')->orderBy('id');
    }

    /** @return HasMany<HrSurveyInvitation, $this> */
    public function invitations(): HasMany
    {
        return $this->hasMany(HrSurveyInvitation::class, 'survey_id');
    }

    /** @return HasMany<HrSurveyResponse, $this> */
    public function responses(): HasMany
    {
        return $this->hasMany(HrSurveyResponse::class, 'survey_id');
    }

    public function kindLabel(): string
    {
        return (self::KINDS[$this->kind] ?? ucfirst($this->kind)).($this->send_day ? ', day '.$this->send_day : '');
    }
}
