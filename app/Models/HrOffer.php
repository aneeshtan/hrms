<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A job offer HR prepares for an application. The pay and the issued letter are encrypted.
 *
 * @property int $application_id
 * @property int|null $company_id
 * @property int|null $grade_id
 * @property string $designation
 * @property CarbonImmutable $start_on
 * @property int $probation_months
 * @property int $notice_months
 * @property string $currency
 * @property string|null $basic
 * @property string|null $housing
 * @property string|null $transport
 * @property string|null $other
 * @property string $range_check
 * @property string $status
 * @property int|null $prepared_by
 * @property int|null $approved_by
 * @property CarbonImmutable|null $approved_at
 * @property string|null $letter_body
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $answered_at
 * @property string|null $answer_note
 */
class HrOffer extends Model
{
    public const DRAFT = 'draft';

    public const APPROVED = 'approved';

    public const SENT = 'sent';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const WITHDRAWN = 'withdrawn';

    public const STATUSES = [self::DRAFT => 'Draft', self::APPROVED => 'Approved', self::SENT => 'Sent', self::ACCEPTED => 'Accepted', self::DECLINED => 'Declined', self::WITHDRAWN => 'Withdrawn'];

    /** How the pay sits against the salary range. */
    public const RANGE_CHECKS = ['inside' => 'Inside the range', 'below' => 'Below the minimum', 'above' => 'Above the maximum', 'none' => 'No salary range set up yet'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'application_id' => 'integer',
            'company_id' => 'integer',
            'grade_id' => 'integer',
            'start_on' => 'immutable_date',
            'probation_months' => 'integer',
            'notice_months' => 'integer',
            'basic' => Vaulted::class,
            'housing' => Vaulted::class,
            'transport' => Vaulted::class,
            'other' => Vaulted::class,
            'prepared_by' => 'integer',
            'approved_by' => 'integer',
            'approved_at' => 'immutable_datetime',
            'letter_body' => Vaulted::class,
            'sent_at' => 'immutable_datetime',
            'answered_at' => 'immutable_datetime',
        ];
    }

    /** The whole month's pay: basic, housing, transport and other together. */
    public function gross(): float
    {
        return round(array_sum(array_map(fn (string $part): float => (float) $this->{$part}, array_keys(EmployeePay::PARTS))), 2);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function statusPill(): string
    {
        return match ($this->status) {
            self::ACCEPTED => 'pill-green',
            self::APPROVED, self::SENT => 'pill-blue',
            self::DRAFT => 'pill-amber',
            default => 'pill-gray',
        };
    }

    /** @return BelongsTo<HrApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(HrApplication::class, 'application_id');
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
    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
