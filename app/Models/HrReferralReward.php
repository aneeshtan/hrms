<?php

namespace App\Models;

use App\Casts\Vaulted;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The reward owed to the person who referred a hire. The rate is kept from the rules of the day; the amount is entered
 * later, because the gross profit it is worked out from is not in HR's data. The amount is encrypted.
 *
 * @property int $application_id
 * @property int $referrer_id
 * @property int|null $hired_user_id
 * @property string $rate
 * @property int $clawback_months
 * @property string|null $amount
 * @property string|null $note
 * @property string $status
 * @property int|null $updated_by
 */
class HrReferralReward extends Model
{
    public const STATUSES = ['pending' => 'Pending', 'approved' => 'Approved', 'paid' => 'Paid', 'clawed_back' => 'Clawed back'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'application_id' => 'integer',
            'referrer_id' => 'integer',
            'hired_user_id' => 'integer',
            'rate' => 'decimal:2',
            'clawback_months' => 'integer',
            'amount' => Vaulted::class,
            'updated_by' => 'integer',
        ];
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /** @return BelongsTo<HrApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(HrApplication::class, 'application_id');
    }

    /** @return BelongsTo<User, $this> */
    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referrer_id');
    }

    /** @return BelongsTo<User, $this> */
    public function hiredUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hired_user_id');
    }
}
