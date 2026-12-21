<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrLeaveApprovalStepFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One step of a leave request's approval, when HR set more than one for the person's company
 * (App\Hr\Approvals\LeaveChain). The steps are fixed when the request is made; the lowest open one is the one it waits
 * at. `approver_id` is the person who decides it; none means the person's HR.
 *
 * @property int $leave_request_id
 * @property int $position
 * @property string $type
 * @property int|null $approver_id
 * @property string $status
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 */
class HrLeaveApprovalStep extends Model
{
    /** @use HasFactory<HrLeaveApprovalStepFactory> */
    use HasFactory;

    public const OPEN = 'open';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    public const CLOSED = 'closed';

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::OPEN];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'leave_request_id' => 'integer',
            'position' => 'integer',
            'approver_id' => 'integer',
            'decided_by' => 'integer',
            'decided_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<LeaveRequest, $this> */
    public function leaveRequest(): BelongsTo
    {
        return $this->belongsTo(LeaveRequest::class);
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
