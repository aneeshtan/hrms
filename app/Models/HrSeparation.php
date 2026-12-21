<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Database\Factories\HrSeparationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * The end of a person's employment: a resignation they submitted, or a termination HR prepared. A resignation goes
 * submitted, acknowledged by the manager, accepted by HR; a termination goes preparing, accepted once a second person
 * approves it. The reason, the evidence note and the exit interview are about the person, so they are encrypted.
 *
 * @property int $user_id
 * @property string $kind
 * @property string $status
 * @property string|null $reason_category
 * @property string|null $reason
 * @property string|null $evidence_note
 * @property CarbonImmutable $submitted_on
 * @property CarbonImmutable|null $requested_last_day
 * @property int $notice_months
 * @property CarbonImmutable|null $earliest_last_day
 * @property CarbonImmutable|null $last_working_day
 * @property string|null $notice_change
 * @property string|null $notice_change_reason
 * @property int $notice_pay_days
 * @property int|null $acknowledged_by
 * @property CarbonImmutable|null $acknowledged_at
 * @property string|null $manager_comment
 * @property int|null $created_by
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property int|null $closed_by
 * @property CarbonImmutable|null $closed_at
 * @property string|null $close_reason
 * @property CarbonImmutable|null $interview_on
 * @property int|null $interviewer_id
 * @property string|null $interview_summary
 * @property bool|null $rehire_eligible
 * @property string|null $asset_override_reason
 * @property int|null $asset_override_by
 * @property CarbonImmutable|null $asset_override_at
 */
class HrSeparation extends Model
{
    /** @use HasFactory<HrSeparationFactory> */
    use HasFactory;

    public const RESIGNATION = 'resignation';

    /** A move to a linked install of the group (App\Hr\Links\LinkTransfers), recorded once the receiver accepted it. */
    public const TRANSFER = 'transfer';

    /** Every way an employment ends; all but a resignation are started by HR. */
    public const KINDS = [
        self::RESIGNATION => 'Resignation',
        'termination' => 'Termination',
        'end_of_contract' => 'End of contract',
        'probation_failure' => 'Probation not passed',
        'redundancy' => 'Redundancy',
        'death' => 'Death in service',
        'retirement' => 'Retirement',
        self::TRANSFER => 'Transfer to a linked install',
    ];

    /** What each kind is recorded as on the employee file (`EmployeeProfile::EXIT_TYPES`). */
    public const EXIT_TYPES = [
        self::RESIGNATION => 'resignation',
        'termination' => 'termination',
        'end_of_contract' => 'end_of_contract',
        'probation_failure' => 'termination',
        'redundancy' => 'termination',
        'death' => 'other',
        'retirement' => 'other',
        self::TRANSFER => 'other',
    ];

    /** Why people say they resign. */
    public const REASONS = [
        'better_offer' => 'Better offer elsewhere',
        'career_growth' => 'Career growth',
        'pay' => 'Pay and benefits',
        'manager' => 'Management',
        'workload' => 'Workload or hours',
        'relocation' => 'Relocation',
        'family' => 'Family or personal',
        'health' => 'Health',
        'study' => 'Further study',
        'other' => 'Other',
    ];

    public const SUBMITTED = 'submitted';

    public const ACKNOWLEDGED = 'acknowledged';

    public const PREPARING = 'preparing';

    public const ACCEPTED = 'accepted';

    public const WITHDRAWN = 'withdrawn';

    public const CANCELLED = 'cancelled';

    /** The statuses in which a separation is still in force. */
    public const OPEN = [self::SUBMITTED, self::ACKNOWLEDGED, self::PREPARING, self::ACCEPTED];

    public const NOTICE_CHANGES = ['waived' => 'Notice waived', 'shortened' => 'Notice shortened'];

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['notice_months' => 1, 'notice_pay_days' => 0];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'reason' => Vaulted::class,
            'evidence_note' => Vaulted::class,
            'interview_summary' => Vaulted::class,
            'submitted_on' => 'immutable_date',
            'requested_last_day' => 'immutable_date',
            'earliest_last_day' => 'immutable_date',
            'last_working_day' => 'immutable_date',
            'interview_on' => 'immutable_date',
            'notice_months' => 'integer',
            'notice_pay_days' => 'integer',
            'acknowledged_by' => 'integer',
            'acknowledged_at' => 'immutable_datetime',
            'created_by' => 'integer',
            'decided_by' => 'integer',
            'decided_at' => 'immutable_datetime',
            'closed_by' => 'integer',
            'closed_at' => 'immutable_datetime',
            'asset_override_by' => 'integer',
            'asset_override_at' => 'immutable_datetime',
            'interviewer_id' => 'integer',
            'rehire_eligible' => 'boolean',
        ];
    }

    public function isResignation(): bool
    {
        return $this->kind === self::RESIGNATION;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function isAccepted(): bool
    {
        return $this->status === self::ACCEPTED;
    }

    /** Waiting for the manager or HR: not yet agreed, not closed. */
    public function isPending(): bool
    {
        return in_array($this->status, [self::SUBMITTED, self::ACKNOWLEDGED, self::PREPARING], true);
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? ucfirst($this->kind);
    }

    /** The reason as it is counted and shown: the category of a resignation, the kind of anything else. */
    public function reasonLabel(): string
    {
        return $this->isResignation() ? (self::REASONS[$this->reason_category] ?? 'Not given') : $this->kindLabel();
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::SUBMITTED => 'Waiting for the manager',
            self::ACKNOWLEDGED => 'Waiting for HR',
            self::PREPARING => 'Waiting for approval',
            self::ACCEPTED => $this->isResignation() ? 'Accepted' : 'Approved',
            self::WITHDRAWN => 'Withdrawn',
            default => 'Cancelled',
        };
    }

    public function statusPill(): string
    {
        return match ($this->status) {
            self::ACCEPTED => 'pill-green',
            self::WITHDRAWN, self::CANCELLED => 'pill-gray',
            default => 'pill-amber',
        };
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

    /** @return BelongsTo<User, $this> */
    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return BelongsTo<User, $this> */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function interviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'interviewer_id');
    }

    /** @return HasOne<HrSettlement, $this> */
    public function settlement(): HasOne
    {
        return $this->hasOne(HrSettlement::class);
    }

    /** The written evidence kept with a termination, in the private document store. @return MorphMany<Document, $this> */
    public function evidence(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable')->where('category', 'hr_separation')->oldest();
    }
}
