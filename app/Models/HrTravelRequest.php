<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Database\Factories\HrTravelRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A business trip a person asks for. It goes to their manager, then, when the trip is abroad or the class asked for
 * is above the policy, to the head of their department, and the travel desk (HR) books it. The cash advance is
 * encrypted.
 *
 * @property int $user_id
 * @property string $purpose
 * @property string $city
 * @property string $country
 * @property int|null $hr_travel_zone_id
 * @property bool $is_international
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property string $travel_class
 * @property string|null $flight_hours
 * @property int $hotel_nights
 * @property string|null $advance_requested
 * @property string $advance_currency
 * @property string|null $advance_paid
 * @property string|null $notes
 * @property string $status
 * @property bool $is_urgent
 * @property string|null $urgent_reason
 * @property bool $class_above_entitlement
 * @property CarbonImmutable|null $submitted_at
 * @property int|null $manager_approved_by
 * @property CarbonImmutable|null $manager_approved_at
 * @property int|null $head_approved_by
 * @property CarbonImmutable|null $head_approved_at
 * @property int|null $booked_by
 * @property CarbonImmutable|null $booked_at
 * @property string|null $flight_reference
 * @property string|null $hotel_reference
 * @property int|null $decided_by
 * @property string|null $decision_note
 * @property CarbonImmutable|null $completed_at
 */
class HrTravelRequest extends Model
{
    /** @use HasFactory<HrTravelRequestFactory> */
    use HasFactory;

    public const DRAFT = 'draft';

    public const WAITING_MANAGER = 'waiting_manager';

    public const WAITING_HEAD = 'waiting_head';

    public const APPROVED = 'approved';

    public const BOOKED = 'booked';

    public const COMPLETED = 'completed';

    public const DECLINED = 'declined';

    public const CANCELLED = 'cancelled';

    public const STATUSES = [
        self::DRAFT => 'Draft',
        self::WAITING_MANAGER => 'Waiting for the manager',
        self::WAITING_HEAD => 'Waiting for the department head',
        self::APPROVED => 'Approved, waiting for booking',
        self::BOOKED => 'Booked',
        self::COMPLETED => 'Completed',
        self::DECLINED => 'Declined',
        self::CANCELLED => 'Cancelled',
    ];

    /** Still on its way to being booked. */
    public const OPEN = [self::DRAFT, self::WAITING_MANAGER, self::WAITING_HEAD, self::APPROVED];

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::DRAFT, 'travel_class' => 'economy', 'advance_currency' => 'USD', 'hotel_nights' => 0];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'hr_travel_zone_id' => 'integer',
            'is_international' => 'boolean',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'flight_hours' => 'decimal:2',
            'hotel_nights' => 'integer',
            'advance_requested' => Vaulted::class,
            'advance_paid' => Vaulted::class,
            'is_urgent' => 'boolean',
            'class_above_entitlement' => 'boolean',
            'submitted_at' => 'immutable_datetime',
            'manager_approved_by' => 'integer',
            'manager_approved_at' => 'immutable_datetime',
            'head_approved_by' => 'integer',
            'head_approved_at' => 'immutable_datetime',
            'booked_by' => 'integer',
            'booked_at' => 'immutable_datetime',
            'decided_by' => 'integer',
            'completed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<HrTravelZone, $this> */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(HrTravelZone::class, 'hr_travel_zone_id');
    }

    /** @return BelongsTo<User, $this> */
    public function managerApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_approved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function headApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'head_approved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function booker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'booked_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return HasMany<HrExpenseClaim, $this> */
    public function claims(): HasMany
    {
        return $this->hasMany(HrExpenseClaim::class);
    }

    /** The calendar days of the trip, first and last included. */
    public function days(): int
    {
        return (int) $this->starts_on->diffInDays($this->ends_on) + 1;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst($this->status);
    }

    public function statusPill(): string
    {
        return match ($this->status) {
            self::BOOKED, self::COMPLETED => 'pill-green',
            self::APPROVED => 'pill-blue',
            self::WAITING_MANAGER, self::WAITING_HEAD => 'pill-amber',
            self::DECLINED => 'pill-red',
            default => 'pill-gray',
        };
    }

    public function classLabel(): string
    {
        return HrTravelBand::CLASSES[$this->travel_class] ?? $this->travel_class;
    }
}
