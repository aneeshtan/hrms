<?php

namespace App\Models;

use Database\Factories\HrSurveyQuestionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One question of a survey.
 *
 * @property int $id
 * @property int $survey_id
 * @property int $position
 * @property string $type
 * @property string $label
 * @property list<string>|null $options
 * @property bool $is_required
 */
class HrSurveyQuestion extends Model
{
    /** @use HasFactory<HrSurveyQuestionFactory> */
    use HasFactory;

    public const RATING = 'rating';

    public const YES_NO = 'yes_no';

    public const CHOICE = 'choice';

    public const TEXT = 'text';

    public const TYPES = [
        self::RATING => 'Rating 1 to 5',
        self::YES_NO => 'Yes or no',
        self::CHOICE => 'One choice from a list',
        self::TEXT => 'Free text',
    ];

    public $timestamps = false;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['survey_id' => 'integer', 'position' => 'integer', 'options' => 'array', 'is_required' => 'boolean'];
    }

    /** @return BelongsTo<HrSurvey, $this> */
    public function survey(): BelongsTo
    {
        return $this->belongsTo(HrSurvey::class, 'survey_id');
    }

    /**
     * The answers a person may pick from; none for free text.
     *
     * @return list<string>
     */
    public function choices(): array
    {
        return match ($this->type) {
            self::RATING => ['1', '2', '3', '4', '5'],
            self::YES_NO => ['Yes', 'No'],
            self::CHOICE => array_values($this->options ?? []),
            default => [],
        };
    }
}
