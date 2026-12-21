<?php

namespace App\Models;

use App\Casts\Vaulted;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The answer to one question in a response: the picked value, or the free text (encrypted).
 *
 * @property int $response_id
 * @property int $question_id
 * @property string|null $value
 * @property string|null $body
 */
class HrSurveyAnswer extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['response_id' => 'integer', 'question_id' => 'integer', 'body' => Vaulted::class];
    }

    /** @return BelongsTo<HrSurveyResponse, $this> */
    public function response(): BelongsTo
    {
        return $this->belongsTo(HrSurveyResponse::class, 'response_id');
    }
}
