<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Database\Factories\EmployeeMovementFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change to a person's place in the organisation from a date on: prepared by someone in HR, approved by someone
 * else, and applied to the staff file on its day. `changes` holds field => {from, to}; a pay change is kept apart as
 * encrypted JSON so pay is never readable from the plain column.
 *
 * @property int $user_id
 * @property string $kind
 * @property CarbonImmutable $effective_on
 * @property array<string, array{from: mixed, to: mixed}>|null $changes
 * @property string|null $pay_change
 * @property string $reason
 * @property string $status
 * @property int|null $created_by
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property CarbonImmutable|null $applied_at
 * @property string|null $decision_note
 */
class EmployeeMovement extends Model
{
    /** @use HasFactory<EmployeeMovementFactory> */
    use HasFactory;

    public const KINDS = [
        'transfer' => 'Transfer',
        'promotion' => 'Promotion',
        'role_change' => 'Role change',
        'manager_change' => 'Manager change',
        'pay_change' => 'Pay change',
        'rehire' => 'Rehire',
        'correction' => 'Correction',
    ];

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const APPLIED = 'applied';

    public const DECLINED = 'declined';

    public const CANCELLED = 'cancelled';

    public const STATUSES = [
        self::PENDING => 'Waiting for approval',
        self::APPROVED => 'Approved',
        self::APPLIED => 'Applied',
        self::DECLINED => 'Declined',
        self::CANCELLED => 'Cancelled',
    ];

    /** The parts of a pay change, beside its currency. */
    public const PAY_PARTS = ['basic', 'housing', 'transport', 'other'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'effective_on' => 'immutable_date',
            'changes' => 'array',
            'pay_change' => Vaulted::class,
            'created_by' => 'integer',
            'decided_by' => 'integer',
            'decided_at' => 'immutable_datetime',
            'applied_at' => 'immutable_datetime',
        ];
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }

    public function isCorrection(): bool
    {
        return $this->kind === 'correction';
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    /**
     * The new pay this movement brings, when it brings one.
     *
     * @return array{currency: string, basic: string, housing: string, transport: string, other: string}|null
     */
    public function pay(): ?array
    {
        $pay = $this->pay_change === null ? null : json_decode($this->pay_change, true);

        return is_array($pay) ? $pay : null;
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> The person in HR who prepared it. */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> The person who approved or declined it. */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
