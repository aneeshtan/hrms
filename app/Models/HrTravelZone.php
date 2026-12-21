<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A zone of the travel policy: a group of countries that share a per diem, a hotel cap and a secondment rate. A zone
 * listing "*" covers every country no other zone lists.
 *
 * @property string $name
 * @property string|null $countries
 * @property string $secondment_daily_rate
 * @property int $sort_order
 * @property bool $is_example
 */
class HrTravelZone extends Model
{
    public const ANY_OTHER = '*';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'secondment_daily_rate' => 'decimal:2',
            'sort_order' => 'integer',
            'is_example' => 'boolean',
        ];
    }

    /**
     * The two-letter country codes the zone lists, upper case.
     *
     * @return list<string>
     */
    public function countryCodes(): array
    {
        return array_values(array_filter(array_map(
            fn (string $code): string => strtoupper(trim($code)),
            explode(',', (string) $this->countries),
        )));
    }

    /** @return HasMany<HrTravelRate, $this> */
    public function rates(): HasMany
    {
        return $this->hasMany(HrTravelRate::class);
    }
}
