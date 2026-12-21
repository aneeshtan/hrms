<?php

namespace App\Models;

use App\Hr\LeaveRules\CustomLeaveType;
use App\Hr\LeaveRules\LeaveTypeCast;
use App\Hr\LeaveType;
use Database\Factories\LeaveAdjustmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Days added to (or, when negative, taken off) a person's leave balance for one year. `kind` is "carry" for leave
 * carried forward from the year before, which is made once per person and year, "manual" for anything HR enters, and
 * "encashment" for days paid out instead of taken. `type` is the key of a built-in kind of leave or one HR entered.
 * Only an approved adjustment counts in the balance: carried-forward leave may wait for HR's approval first.
 *
 * @property int $user_id
 * @property int $year
 * @property LeaveType|CustomLeaveType $type
 * @property string $kind
 * @property float $days
 * @property string|null $note
 * @property string $status
 */
class LeaveAdjustment extends Model
{
    /** @use HasFactory<LeaveAdjustmentFactory> */
    use HasFactory;

    public const KIND_MANUAL = 'manual';

    public const KIND_CARRY = 'carry';

    public const KIND_ENCASHMENT = 'encashment';

    public const APPROVED = 'approved';

    public const PENDING = 'pending';

    public const DECLINED = 'declined';

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::APPROVED];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['user_id' => 'integer', 'year' => 'integer', 'type' => LeaveTypeCast::class, 'days' => 'float'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
