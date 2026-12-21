<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrSalaryRangeSetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A set of salary ranges from a date on, prepared by one person in HR and approved by another. The latest approved
 * set whose date has come is the one in force.
 *
 * @property string $name
 * @property string|null $company_kind
 * @property string|null $city_tier
 * @property CarbonImmutable $effective_on
 * @property string $status
 * @property int|null $prepared_by
 * @property int|null $approved_by
 * @property CarbonImmutable|null $approved_at
 */
class HrSalaryRangeSet extends Model
{
    /** @use HasFactory<HrSalaryRangeSetFactory> */
    use HasFactory;

    public const DRAFT = 'draft';

    public const APPROVED = 'approved';

    public const STATUSES = [self::DRAFT => 'Draft', self::APPROVED => 'Approved'];

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::DRAFT];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'effective_on' => 'immutable_date',
            'prepared_by' => 'integer',
            'approved_by' => 'integer',
            'approved_at' => 'immutable_datetime',
        ];
    }

    public function isApproved(): bool
    {
        return $this->status === self::APPROVED;
    }

    /** @return HasMany<HrSalaryRange, $this> */
    public function ranges(): HasMany
    {
        return $this->hasMany(HrSalaryRange::class, 'range_set_id');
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
