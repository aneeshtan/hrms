<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An increment, promotion or bonus letter: drafted by one person in HR from the country's template and issued by
 * another once the review or bonus is final. The text carries pay, so it is encrypted.
 *
 * @property int $user_id
 * @property string $kind
 * @property int|null $comp_review_id
 * @property int|null $bonus_run_id
 * @property string|null $body
 * @property string $status
 * @property string|null $reference
 * @property int|null $prepared_by
 * @property int|null $issued_by
 * @property CarbonImmutable|null $issued_at
 */
class HrRewardLetter extends Model
{
    public const KINDS = ['increment' => 'Increment letter', 'promotion' => 'Promotion letter', 'bonus' => 'Bonus letter'];

    public const DRAFT = 'draft';

    public const ISSUED = 'issued';

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::DRAFT];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'comp_review_id' => 'integer',
            'bonus_run_id' => 'integer',
            'body' => Vaulted::class,
            'prepared_by' => 'integer',
            'issued_by' => 'integer',
            'issued_at' => 'immutable_datetime',
        ];
    }

    public function isIssued(): bool
    {
        return $this->status === self::ISSUED;
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<HrCompReview, $this> */
    public function review(): BelongsTo
    {
        return $this->belongsTo(HrCompReview::class, 'comp_review_id');
    }

    /** @return BelongsTo<HrBonusRun, $this> */
    public function bonusRun(): BelongsTo
    {
        return $this->belongsTo(HrBonusRun::class, 'bonus_run_id');
    }

    /** @return BelongsTo<User, $this> */
    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    /** @return BelongsTo<User, $this> */
    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }
}
