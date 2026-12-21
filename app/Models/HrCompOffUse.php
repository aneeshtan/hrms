<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The part of a comp-off credit a leave request draws on. It is removed when that leave is declined or cancelled, so
 * the credit can be used again.
 *
 * @property int $credit_id
 * @property int $leave_request_id
 * @property float $days
 */
class HrCompOffUse extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['credit_id' => 'integer', 'leave_request_id' => 'integer', 'days' => 'float'];
    }

    /** @return BelongsTo<HrCompOffCredit, $this> */
    public function credit(): BelongsTo
    {
        return $this->belongsTo(HrCompOffCredit::class, 'credit_id');
    }

    /** @return BelongsTo<LeaveRequest, $this> */
    public function leaveRequest(): BelongsTo
    {
        return $this->belongsTo(LeaveRequest::class);
    }
}
