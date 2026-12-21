<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Database\Factories\HrRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A request a person raised with HR or IT. It carries a copy of its category's label, queue and targets, and the two
 * moments it is held to. While it waits for the person, or is resolved, its clock is stopped (`clock_stopped_at`) and
 * that time is added back to the resolution target when work starts again. The details can be about pay, health or a
 * complaint, so they are encrypted.
 *
 * @property int $user_id
 * @property string $category
 * @property string $category_label
 * @property string $queue
 * @property bool $confidential
 * @property string $subject
 * @property string $details
 * @property string $status
 * @property int|null $assignee_id
 * @property int $response_hours
 * @property int $resolution_days
 * @property CarbonImmutable|null $first_response_due_at
 * @property CarbonImmutable|null $first_responded_at
 * @property CarbonImmutable|null $resolution_due_at
 * @property CarbonImmutable|null $clock_stopped_at
 * @property CarbonImmutable|null $resolved_at
 * @property CarbonImmutable|null $closed_at
 * @property CarbonImmutable|null $response_escalated_at
 * @property CarbonImmutable|null $resolution_escalated_at
 */
class HrRequest extends Model
{
    /** @use HasFactory<HrRequestFactory> */
    use HasFactory;

    public const OPEN = 'open';

    public const IN_PROGRESS = 'in_progress';

    public const WAITING = 'waiting';

    public const RESOLVED = 'resolved';

    public const CLOSED = 'closed';

    /** @var array<string, string> */
    public const STATUSES = [
        self::OPEN => 'Open',
        self::IN_PROGRESS => 'In progress',
        self::WAITING => 'Waiting for the person',
        self::RESOLVED => 'Resolved',
        self::CLOSED => 'Closed',
    ];

    /** The statuses in which someone still has work to do. */
    public const ACTIVE = [self::OPEN, self::IN_PROGRESS, self::WAITING];

    public const QUEUE_HR = 'hr';

    public const QUEUE_IT = 'it';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'confidential' => 'boolean',
            'details' => Vaulted::class,
            'assignee_id' => 'integer',
            'response_hours' => 'integer',
            'resolution_days' => 'integer',
            'first_response_due_at' => 'immutable_datetime',
            'first_responded_at' => 'immutable_datetime',
            'resolution_due_at' => 'immutable_datetime',
            'clock_stopped_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'response_escalated_at' => 'immutable_datetime',
            'resolution_escalated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    /** @return HasMany<HrRequestReply, $this> */
    public function replies(): HasMany
    {
        return $this->hasMany(HrRequestReply::class)->orderBy('created_at')->orderBy('id');
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function statusPill(): string
    {
        return match ($this->status) {
            self::OPEN => 'pill-blue',
            self::IN_PROGRESS, self::WAITING => 'pill-amber',
            self::RESOLVED => 'pill-green',
            default => 'pill-gray',
        };
    }

    /** "Request 0042": how the request is named in notices and on the page. */
    public function reference(): string
    {
        return 'Request '.str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
    }
}
