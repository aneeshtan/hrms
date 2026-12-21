<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An allowance or benefit of the catalogue: who it is for (a country, a range of grades), how much and how often.
 * The amount is a fixed figure, or an upper limit when `is_limit` is set.
 *
 * @property string $name
 * @property string|null $description
 * @property string|null $country
 * @property int|null $grade_from_id
 * @property int|null $grade_to_id
 * @property string|null $amount
 * @property bool $is_limit
 * @property string $currency
 * @property string $frequency
 * @property bool $is_active
 */
class HrBenefit extends Model
{
    public const FREQUENCIES = ['monthly' => 'Every month', 'yearly' => 'Every year', 'one_off' => 'Once', 'per_claim' => 'Per claim'];

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['currency' => 'USD', 'frequency' => 'monthly', 'is_limit' => false, 'is_active' => true];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'grade_from_id' => 'integer',
            'grade_to_id' => 'integer',
            'amount' => 'decimal:2',
            'is_limit' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<HrGrade, $this> */
    public function gradeFrom(): BelongsTo
    {
        return $this->belongsTo(HrGrade::class, 'grade_from_id');
    }

    /** @return BelongsTo<HrGrade, $this> */
    public function gradeTo(): BelongsTo
    {
        return $this->belongsTo(HrGrade::class, 'grade_to_id');
    }

    /** @return HasMany<EmployeeBenefit, $this> */
    public function enrolments(): HasMany
    {
        return $this->hasMany(EmployeeBenefit::class, 'benefit_id');
    }
}
