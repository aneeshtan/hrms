<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * The lowest monthly pay the law of a country allows, from a date on. Any pay below it is flagged.
 *
 * @property string $country
 * @property string $currency
 * @property string $monthly_amount
 * @property CarbonImmutable $effective_on
 * @property int|null $created_by
 */
class HrMinimumWage extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'monthly_amount' => 'decimal:2',
            'effective_on' => 'immutable_date',
            'created_by' => 'integer',
        ];
    }
}
