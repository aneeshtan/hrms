<?php

namespace App\Models;

use App\Hr\LeaveRules\CustomLeaveType;
use App\Hr\LeaveRules\LeaveTypeCast;
use App\Hr\LeaveStatus;
use App\Hr\LeaveType;
use Carbon\CarbonImmutable;
use Database\Factories\LeaveRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A request for time off. `days` is the number of days it uses, counted when it was made by the rules of the person's
 * company. `type` is the key of the kind of leave: a built-in App\Hr\LeaveType case, or a CustomLeaveType when HR
 * entered the kind as data. `document_id` is the supporting document (a medical certificate) when one was attached.
 *
 * @property int $user_id
 * @property int|null $requested_by Who in HR asked for it, when the person could not ask themselves.
 * @property LeaveType|CustomLeaveType $type
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property bool $half_day
 * @property float $days
 * @property string|null $reason
 * @property LeaveStatus $status
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_note
 * @property string|null $document_id
 * @property int|null $leave_import_id The past-leave import it came from, when HR loaded it from a file.
 */
class LeaveRequest extends Model
{
    /** @use HasFactory<LeaveRequestFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'requested_by' => 'integer',
            'replacement_id' => 'integer',
            'type' => LeaveTypeCast::class,
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'half_day' => 'boolean',
            'days' => 'float',
            'status' => LeaveStatus::class,
            'decided_by' => 'integer',
            'decided_at' => 'immutable_datetime',
            'leave_import_id' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The person in HR who asked for it on the person's behalf. @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * The colleague who covers for the person during this leave: once it is approved they receive the person's work
     * notices and tasks, and decide for them (App\Hr\Approvals\LeaveCover).
     *
     * @return BelongsTo<User, $this>
     */
    public function replacement(): BelongsTo
    {
        return $this->belongsTo(User::class, 'replacement_id');
    }

    public function isOnBehalf(): bool
    {
        return $this->requested_by !== null;
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /** @return BelongsTo<HrLeaveImport, $this> */
    public function leaveImport(): BelongsTo
    {
        return $this->belongsTo(HrLeaveImport::class, 'leave_import_id');
    }

    /** Whether HR loaded this leave from a file of past leave rather than the person asking for it. */
    public function isImported(): bool
    {
        return $this->leave_import_id !== null;
    }

    /** The comp-off credit this request draws on. @return HasMany<HrCompOffUse, $this> */
    public function compOffUses(): HasMany
    {
        return $this->hasMany(HrCompOffUse::class);
    }

    /** "3 Feb 2027" for one day, "3 Feb – 7 Feb 2027" for a range. */
    public function period(): string
    {
        return $this->starts_on->equalTo($this->ends_on)
            ? $this->starts_on->format('j M Y').($this->half_day ? ' (half day)' : '')
            : $this->starts_on->format('j M').' – '.$this->ends_on->format('j M Y');
    }
}
