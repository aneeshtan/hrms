<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Database\Factories\HrRequisitionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A request to hire: raised by a manager or HR, approved by the requester's manager and then HR. The budgeted monthly
 * salary is encrypted.
 *
 * @property string $title
 * @property int|null $department_id
 * @property int|null $company_id
 * @property int|null $grade_id
 * @property string $reason
 * @property int|null $replaces_user_id
 * @property int $headcount
 * @property string|null $budget_monthly
 * @property string|null $description
 * @property string|null $location
 * @property string $employment_type
 * @property list<string>|null $criteria
 * @property int $requested_by
 * @property int|null $hiring_manager_id
 * @property int|null $manager_approver_id
 * @property string $status
 * @property string|null $approval_step
 * @property CarbonImmutable|null $submitted_at
 * @property CarbonImmutable|null $manager_approved_at
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_note
 * @property int|null $position_id
 * @property string|null $closed_reason
 * @property CarbonImmutable|null $closed_at
 */
class HrRequisition extends Model
{
    /** @use HasFactory<HrRequisitionFactory> */
    use HasFactory;

    public const DRAFT = 'draft';

    public const WAITING = 'waiting';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    public const CLOSED = 'closed';

    public const STATUSES = [self::DRAFT => 'Draft', self::WAITING => 'Waiting for approval', self::APPROVED => 'Approved', self::DECLINED => 'Declined', self::CLOSED => 'Closed'];

    public const REASONS = ['new' => 'New headcount', 'replacement' => 'Replacement of a leaver'];

    public const CLOSE_REASONS = ['filled' => 'Filled', 'cancelled' => 'Cancelled'];

    /** The approval steps: the requester's manager first, then HR. */
    public const STEP_MANAGER = 'manager';

    public const STEP_HR = 'hr';

    /** What interviewers rate when HR has not chosen otherwise. */
    public const DEFAULT_CRITERIA = ['Role skills', 'Communication', 'Culture fit', 'Motivation'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'department_id' => 'integer',
            'company_id' => 'integer',
            'grade_id' => 'integer',
            'replaces_user_id' => 'integer',
            'position_id' => 'integer',
            'headcount' => 'integer',
            'budget_monthly' => Vaulted::class,
            'criteria' => 'array',
            'requested_by' => 'integer',
            'hiring_manager_id' => 'integer',
            'manager_approver_id' => 'integer',
            'submitted_at' => 'immutable_datetime',
            'manager_approved_at' => 'immutable_datetime',
            'decided_by' => 'integer',
            'decided_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
        ];
    }

    /** @return list<string> */
    public function criteriaList(): array
    {
        $criteria = array_values(array_filter((array) ($this->criteria ?? []), fn (mixed $line): bool => is_string($line) && trim($line) !== ''));

        return $criteria === [] ? self::DEFAULT_CRITERIA : $criteria;
    }

    public function statusLabel(): string
    {
        if ($this->status === self::WAITING) {
            return $this->approval_step === self::STEP_MANAGER ? 'Waiting for the manager' : 'Waiting for HR';
        }

        if ($this->status === self::CLOSED && $this->closed_reason !== null) {
            return 'Closed: '.lcfirst(self::CLOSE_REASONS[$this->closed_reason] ?? $this->closed_reason);
        }

        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function statusPill(): string
    {
        return match ($this->status) {
            self::APPROVED => 'pill-green',
            self::WAITING => 'pill-amber',
            self::DECLINED => 'pill-red',
            default => 'pill-gray',
        };
    }

    public function isOpen(): bool
    {
        return $this->status === self::APPROVED;
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<HrPosition, $this> The position whose free seats it hires for, when it names one. */
    public function position(): BelongsTo
    {
        return $this->belongsTo(HrPosition::class, 'position_id');
    }

    /** @return BelongsTo<HrCompany, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(HrCompany::class, 'company_id');
    }

    /** @return BelongsTo<HrGrade, $this> */
    public function grade(): BelongsTo
    {
        return $this->belongsTo(HrGrade::class, 'grade_id');
    }

    /** @return BelongsTo<User, $this> */
    public function replaces(): BelongsTo
    {
        return $this->belongsTo(User::class, 'replaces_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function hiringManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hiring_manager_id');
    }

    /** @return BelongsTo<User, $this> */
    public function managerApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_approver_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return HasMany<HrApplication, $this> */
    public function applications(): HasMany
    {
        return $this->hasMany(HrApplication::class, 'requisition_id');
    }
}
