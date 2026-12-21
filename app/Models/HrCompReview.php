<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrCompReviewFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A yearly compensation review: the rules HR set for it (inflation, merit matrix, promotion, budget) and a line per
 * person. One person in HR opens it and a different one finalises it, which turns each line into a pay change.
 *
 * @property int $year
 * @property string $name
 * @property CarbonImmutable $effective_on
 * @property string $basis
 * @property string $inflation_pct
 * @property array<string, float>|null $inflation_by_country
 * @property array<string, array<string, float>> $merit_matrix
 * @property string $promotion_pct
 * @property string $budget_pct
 * @property string $manager_points
 * @property string $status
 * @property int|null $prepared_by
 * @property int|null $finalised_by
 * @property CarbonImmutable|null $finalised_at
 */
class HrCompReview extends Model
{
    /** @use HasFactory<HrCompReviewFactory> */
    use HasFactory;

    public const OPEN = 'open';

    public const FINALISED = 'finalised';

    public const STATUSES = [self::OPEN => 'Open', self::FINALISED => 'Finalised'];

    public const BASES = ['gross' => 'Gross pay (every part rises)', 'basic' => 'Basic pay only'];

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::OPEN, 'basis' => 'gross'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'year' => 'integer',
            'effective_on' => 'immutable_date',
            'inflation_pct' => 'decimal:2',
            'inflation_by_country' => 'array',
            'merit_matrix' => 'array',
            'promotion_pct' => 'decimal:2',
            'budget_pct' => 'decimal:2',
            'manager_points' => 'decimal:2',
            'prepared_by' => 'integer',
            'finalised_by' => 'integer',
            'finalised_at' => 'immutable_datetime',
        ];
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    public function isFinalised(): bool
    {
        return $this->status === self::FINALISED;
    }

    /** @return HasMany<HrCompReviewLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(HrCompReviewLine::class, 'comp_review_id');
    }

    /** @return BelongsTo<User, $this> */
    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    /** @return BelongsTo<User, $this> */
    public function finaliser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalised_by');
    }
}
