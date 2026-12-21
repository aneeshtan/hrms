<?php

namespace App\Models;

use App\Casts\Vaulted;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person in a bonus run: whether they qualify, what the amount was worked out from, and the amount. The pay it
 * starts from and the amount are encrypted text.
 *
 * @property int $bonus_run_id
 * @property int $user_id
 * @property int|null $grade_id
 * @property bool $eligible
 * @property string|null $note
 * @property string|null $rating
 * @property string $bonus_months
 * @property string $months_served
 * @property string $multiplier
 * @property string $currency
 * @property string|null $base_amount
 * @property string|null $amount
 */
class HrBonusLine extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'bonus_run_id' => 'integer',
            'user_id' => 'integer',
            'grade_id' => 'integer',
            'eligible' => 'boolean',
            'rating' => 'decimal:1',
            'bonus_months' => 'decimal:2',
            'months_served' => 'decimal:2',
            'multiplier' => 'decimal:2',
            'base_amount' => Vaulted::class,
            'amount' => Vaulted::class,
        ];
    }

    /** @return BelongsTo<HrBonusRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(HrBonusRun::class, 'bonus_run_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<HrGrade, $this> */
    public function grade(): BelongsTo
    {
        return $this->belongsTo(HrGrade::class, 'grade_id');
    }
}
