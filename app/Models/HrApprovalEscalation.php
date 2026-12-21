<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrApprovalEscalationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An item waiting at a manager step that the approver was reminded about, or that was escalated so someone else may
 * decide it too (App\Hr\Approvals\Escalations). `subject_type` is one of App\Hr\Approvals\ManagerStep::SUBJECTS;
 * `target` one of App\Hr\Approvals\ApprovalSettings::TARGETS, with the person in `target_id` (none for HR).
 *
 * @property string $subject_type
 * @property int $subject_id
 * @property string $step
 * @property CarbonImmutable|null $reminded_at
 * @property CarbonImmutable|null $escalated_at
 * @property string|null $target
 * @property int|null $target_id
 */
class HrApprovalEscalation extends Model
{
    /** @use HasFactory<HrApprovalEscalationFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'reminded_at' => 'immutable_datetime',
            'escalated_at' => 'immutable_datetime',
            'target_id' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function targetPerson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_id');
    }
}
