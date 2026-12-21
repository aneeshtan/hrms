<?php

namespace App\Models;

use App\Casts\Vaulted;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An improvement plan for a person. Seen only by HR, the person and the person's manager and second-level manager.
 * Its text is encrypted.
 *
 * @property int $id
 * @property int|null $appraisal_id
 * @property int $user_id
 * @property string $objectives
 * @property string|null $support
 * @property list<string>|null $review_dates
 * @property string $outcome
 * @property string|null $outcome_note
 * @property int|null $created_by
 */
class HrPip extends Model
{
    public const OUTCOMES = [
        'open' => 'In progress',
        'extended' => 'Extended',
        'completed' => 'Completed successfully',
        'not_met' => 'Not met',
    ];

    protected $table = 'hr_pips';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'appraisal_id' => 'integer',
            'user_id' => 'integer',
            'objectives' => Vaulted::class,
            'support' => Vaulted::class,
            'review_dates' => 'array',
            'outcome_note' => Vaulted::class,
            'created_by' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<HrAppraisal, $this> */
    public function appraisal(): BelongsTo
    {
        return $this->belongsTo(HrAppraisal::class, 'appraisal_id');
    }

    public function outcomeLabel(): string
    {
        return self::OUTCOMES[$this->outcome] ?? $this->outcome;
    }
}
