<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The bonus of a year: the rules it was worked out with and a line per person. One person in HR prepares it and a
 * different one approves it; then it is downloaded for payroll.
 *
 * @property int $year
 * @property string $basis
 * @property CarbonImmutable $joined_before
 * @property CarbonImmutable $pay_on
 * @property array<string, float> $multipliers
 * @property string $status
 * @property int|null $prepared_by
 * @property int|null $approved_by
 * @property CarbonImmutable|null $approved_at
 */
class HrBonusRun extends Model
{
    public const DRAFT = 'draft';

    public const APPROVED = 'approved';

    public const STATUSES = [self::DRAFT => 'Draft', self::APPROVED => 'Approved'];

    public const BASES = ['basic' => 'Basic pay', 'gross' => 'Gross pay'];

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::DRAFT, 'basis' => 'basic'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'year' => 'integer',
            'joined_before' => 'immutable_date',
            'pay_on' => 'immutable_date',
            'multipliers' => 'array',
            'prepared_by' => 'integer',
            'approved_by' => 'integer',
            'approved_at' => 'immutable_datetime',
        ];
    }

    public function isApproved(): bool
    {
        return $this->status === self::APPROVED;
    }

    /** @return HasMany<HrBonusLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(HrBonusLine::class, 'bonus_run_id');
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
