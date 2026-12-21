<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person enrolled in an allowance or benefit from a date on. Their amount is encrypted text.
 *
 * @property int $user_id
 * @property int $benefit_id
 * @property string|null $amount
 * @property string $currency
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property string|null $note
 * @property int|null $created_by
 */
class EmployeeBenefit extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'benefit_id' => 'integer',
            'amount' => Vaulted::class,
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'created_by' => 'integer',
        ];
    }

    /** @return BelongsTo<HrBenefit, $this> */
    public function benefit(): BelongsTo
    {
        return $this->belongsTo(HrBenefit::class, 'benefit_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
