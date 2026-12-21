<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One round of a probation decision (App\Hr\Probation\Probations): waiting for the manager's recommendation, then for
 * HR's approval, then decided.
 *
 * @property int $id
 * @property int $user_id
 * @property CarbonImmutable $ends_on
 * @property string $status
 * @property string|null $recommendation
 * @property CarbonImmutable|null $extend_to
 * @property string|null $reason
 * @property int|null $recommended_by
 * @property CarbonImmutable|null $recommended_at
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_note
 */
class HrProbationReview extends Model
{
    public const WAITING_MANAGER = 'manager';

    public const WAITING_HR = 'hr';

    public const DECIDED = 'decided';

    public const STATUSES = [self::WAITING_MANAGER => 'Waiting for the manager', self::WAITING_HR => 'Waiting for HR', self::DECIDED => 'Decided'];

    public const CONFIRM = 'confirm';

    public const EXTEND = 'extend';

    public const END = 'end';

    public const RECOMMENDATIONS = [self::CONFIRM => 'Confirm', self::EXTEND => 'Extend', self::END => 'Do not confirm'];

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::WAITING_MANAGER];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'ends_on' => 'immutable_date',
            'extend_to' => 'immutable_date',
            'recommended_by' => 'integer',
            'recommended_at' => 'immutable_datetime',
            'decided_by' => 'integer',
            'decided_at' => 'immutable_datetime',
        ];
    }

    public function isOpen(): bool
    {
        return $this->status !== self::DECIDED;
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function recommender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recommended_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
