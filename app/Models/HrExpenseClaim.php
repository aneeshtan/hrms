<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Database\Factories\HrExpenseClaimFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An expense claim, for a completed trip or on its own. The manager approves it, then HR, who converts it to the
 * person's pay currency and says how it is paid: with a month's salary, or directly on a date. The totals and the trip
 * report are encrypted.
 *
 * @property int $user_id
 * @property int|null $hr_travel_request_id
 * @property string $title
 * @property string $status
 * @property string|null $trip_report
 * @property bool $is_late
 * @property string|null $late_reason
 * @property CarbonImmutable|null $submitted_at
 * @property int|null $manager_approved_by
 * @property CarbonImmutable|null $manager_approved_at
 * @property string|null $pay_currency
 * @property array<string, float>|null $rates
 * @property string|null $rates_source
 * @property string|null $total
 * @property string|null $advance_deducted
 * @property string|null $payable
 * @property string|null $payment_method
 * @property CarbonImmutable|null $payment_month
 * @property CarbonImmutable|null $paid_on
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_note
 */
class HrExpenseClaim extends Model
{
    /** @use HasFactory<HrExpenseClaimFactory> */
    use HasFactory;

    public const DRAFT = 'draft';

    public const WAITING_MANAGER = 'waiting_manager';

    public const WAITING_HR = 'waiting_hr';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    public const STATUSES = [
        self::DRAFT => 'Draft',
        self::WAITING_MANAGER => 'Waiting for the manager',
        self::WAITING_HR => 'Waiting for HR',
        self::APPROVED => 'Approved',
        self::DECLINED => 'Declined',
    ];

    public const PAID_WITH_SALARY = 'salary';

    public const PAID_DIRECTLY = 'direct';

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::DRAFT];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'hr_travel_request_id' => 'integer',
            'trip_report' => Vaulted::class,
            'is_late' => 'boolean',
            'submitted_at' => 'immutable_datetime',
            'manager_approved_by' => 'integer',
            'manager_approved_at' => 'immutable_datetime',
            'rates' => 'array',
            'total' => Vaulted::class,
            'advance_deducted' => Vaulted::class,
            'payable' => Vaulted::class,
            'payment_month' => 'immutable_date',
            'paid_on' => 'immutable_date',
            'decided_by' => 'integer',
            'decided_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<HrTravelRequest, $this> */
    public function trip(): BelongsTo
    {
        return $this->belongsTo(HrTravelRequest::class, 'hr_travel_request_id');
    }

    /** @return HasMany<HrExpenseLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(HrExpenseLine::class)->chaperone('claim')->orderBy('spent_on')->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function managerApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_approved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** A claim for a trip's costs, rather than for anything else, such as medical or education. */
    public function isForTrip(): bool
    {
        return $this->hr_travel_request_id !== null;
    }

    /** @return array<string, string> The kinds of expense this claim takes. */
    public function categories(): array
    {
        return $this->isForTrip() ? HrExpenseLine::TRIP_CATEGORIES : HrExpenseLine::OTHER_CATEGORIES;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst($this->status);
    }

    public function statusPill(): string
    {
        return match ($this->status) {
            self::APPROVED => 'pill-green',
            self::WAITING_MANAGER, self::WAITING_HR => 'pill-amber',
            self::DECLINED => 'pill-red',
            default => 'pill-gray',
        };
    }

    /** How an approved claim is paid, in words. */
    public function paymentLabel(): ?string
    {
        return match ($this->payment_method) {
            self::PAID_WITH_SALARY => 'Paid with salary in '.$this->payment_month?->format('F Y'),
            self::PAID_DIRECTLY => 'Paid directly on '.$this->paid_on?->format('j M Y'),
            default => null,
        };
    }
}
