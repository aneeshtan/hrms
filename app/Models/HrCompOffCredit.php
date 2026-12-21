<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrCompOffCreditFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Comp-off credit: a day or half day a person worked on a weekend or public holiday, to be taken off later. Once
 * approved it can be used for comp-off leave until `expires_on`, three months after the day worked.
 *
 * @property int $user_id
 * @property CarbonImmutable $worked_on
 * @property float $days
 * @property string $reason
 * @property string $status
 * @property CarbonImmutable $expires_on
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_note
 */
class HrCompOffCredit extends Model
{
    /** @use HasFactory<HrCompOffCreditFactory> */
    use HasFactory;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    public const STATUSES = [self::PENDING => 'Waiting', self::APPROVED => 'Approved', self::DECLINED => 'Declined'];

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::PENDING];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'worked_on' => 'immutable_date',
            'days' => 'float',
            'expires_on' => 'immutable_date',
            'decided_by' => 'integer',
            'decided_at' => 'immutable_datetime',
        ];
    }

    /** What is still unused of this credit. Needs `uses` loaded to avoid a query per credit. */
    public function remaining(): float
    {
        return max(0.0, $this->days - (float) $this->uses->sum('days'));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return HasMany<HrCompOffUse, $this> */
    public function uses(): HasMany
    {
        return $this->hasMany(HrCompOffUse::class, 'credit_id');
    }
}
