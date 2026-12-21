<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Database\Factories\HrLeaveEncashmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Days of leave paid out instead of taken (App\Hr\LeaveRules\LeaveEncashments). HR with access to pay records it;
 * someone else approves it; it then comes off the balance and is paid as a one-off line of the company's next pay run.
 * The daily rate and the amount are kept encrypted like other pay figures.
 *
 * @property int $user_id
 * @property int|null $company_id
 * @property string $leave_type
 * @property int $year
 * @property string $days
 * @property string $daily_rate
 * @property string $amount
 * @property string $currency
 * @property int $divisor
 * @property string|null $note
 * @property string $status
 * @property int|null $created_by
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property int|null $adjustment_id
 */
class HrLeaveEncashment extends Model
{
    /** @use HasFactory<HrLeaveEncashmentFactory> */
    use HasFactory;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    public const STATUSES = [self::PENDING => 'Waiting for approval', self::APPROVED => 'Approved', self::DECLINED => 'Declined'];

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::PENDING, 'divisor' => 30];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'company_id' => 'integer',
            'year' => 'integer',
            'days' => 'decimal:1',
            'daily_rate' => Vaulted::class,
            'amount' => Vaulted::class,
            'divisor' => 'integer',
            'created_by' => 'integer',
            'decided_by' => 'integer',
            'decided_at' => 'immutable_datetime',
            'adjustment_id' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
