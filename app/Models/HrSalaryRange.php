<?php

namespace App\Models;

use Database\Factories\HrSalaryRangeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The monthly pay range of a grade in a range set: for the whole group, or for one company, and optionally one city
 * tier. Ranges are not personal data, so the amounts are plain decimals.
 *
 * @property int $range_set_id
 * @property int|null $grade_id
 * @property int|null $company_id
 * @property string|null $city_tier
 * @property string $currency
 * @property string $min_monthly
 * @property string $mid_monthly
 * @property string $max_monthly
 */
class HrSalaryRange extends Model
{
    /** @use HasFactory<HrSalaryRangeFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'range_set_id' => 'integer',
            'grade_id' => 'integer',
            'company_id' => 'integer',
            'min_monthly' => 'decimal:2',
            'mid_monthly' => 'decimal:2',
            'max_monthly' => 'decimal:2',
        ];
    }

    /** @return array{currency: string, min: float, mid: float, max: float} */
    public function toRange(): array
    {
        return ['currency' => $this->currency, 'min' => (float) $this->min_monthly, 'mid' => (float) $this->mid_monthly, 'max' => (float) $this->max_monthly];
    }

    /** @return BelongsTo<HrSalaryRangeSet, $this> */
    public function rangeSet(): BelongsTo
    {
        return $this->belongsTo(HrSalaryRangeSet::class, 'range_set_id');
    }

    /** @return BelongsTo<HrGrade, $this> */
    public function grade(): BelongsTo
    {
        return $this->belongsTo(HrGrade::class, 'grade_id');
    }

    /** @return BelongsTo<HrCompany, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(HrCompany::class, 'company_id');
    }
}
