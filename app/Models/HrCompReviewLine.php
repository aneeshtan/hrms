<?php

namespace App\Models;

use App\Casts\Vaulted;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person in a compensation review: their pay when the review opened, the parts of the proposed increase in
 * percentage points, and the new pay. The pay figures and the reasons are encrypted text.
 *
 * @property int $comp_review_id
 * @property int $user_id
 * @property int|null $manager_id
 * @property string|null $country
 * @property string $currency
 * @property string|null $current_pay
 * @property string|null $new_pay
 * @property string|null $increase_amount
 * @property string|null $rating
 * @property string|null $compa_ratio
 * @property bool $promoted
 * @property int|null $new_grade_id
 * @property string $inflation_pct
 * @property string $merit_pct
 * @property string $correction_pct
 * @property string $promotion_pct
 * @property string $manager_adjust_pct
 * @property string $hr_adjust_pct
 * @property string|null $manager_reason
 * @property string|null $hr_reason
 * @property int|null $movement_id
 */
class HrCompReviewLine extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'comp_review_id' => 'integer',
            'user_id' => 'integer',
            'manager_id' => 'integer',
            'current_pay' => Vaulted::class,
            'new_pay' => Vaulted::class,
            'increase_amount' => Vaulted::class,
            'rating' => 'decimal:1',
            'compa_ratio' => 'decimal:3',
            'promoted' => 'boolean',
            'new_grade_id' => 'integer',
            'inflation_pct' => 'decimal:2',
            'merit_pct' => 'decimal:2',
            'correction_pct' => 'decimal:2',
            'promotion_pct' => 'decimal:2',
            'manager_adjust_pct' => 'decimal:2',
            'hr_adjust_pct' => 'decimal:2',
            'manager_reason' => Vaulted::class,
            'hr_reason' => Vaulted::class,
            'movement_id' => 'integer',
        ];
    }

    /** The whole proposed increase in percent: inflation, merit, correction, promotion and both adjustments. */
    public function totalPct(): float
    {
        return round((float) $this->inflation_pct + (float) $this->merit_pct + (float) $this->correction_pct
            + (float) $this->promotion_pct + (float) $this->manager_adjust_pct + (float) $this->hr_adjust_pct, 2);
    }

    /**
     * Pay parts by name, from the current or the new pay.
     *
     * @return array<string, float>
     */
    public function parts(string $which = 'current'): array
    {
        $decoded = json_decode((string) ($which === 'new' ? $this->new_pay : $this->current_pay), true);
        $parts = [];

        foreach (array_keys(EmployeePay::PARTS) as $part) {
            $parts[$part] = (float) (is_array($decoded) ? ($decoded[$part] ?? 0) : 0);
        }

        return $parts;
    }

    public function gross(string $which = 'current'): float
    {
        return round(array_sum($this->parts($which)), 2);
    }

    /** @return BelongsTo<HrCompReview, $this> */
    public function review(): BelongsTo
    {
        return $this->belongsTo(HrCompReview::class, 'comp_review_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    /** @return BelongsTo<HrGrade, $this> */
    public function newGrade(): BelongsTo
    {
        return $this->belongsTo(HrGrade::class, 'new_grade_id');
    }
}
