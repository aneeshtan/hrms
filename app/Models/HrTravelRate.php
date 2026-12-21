<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The per diem and the hotel cap per night, in US dollars, for one zone and one grade band.
 *
 * @property int $hr_travel_zone_id
 * @property int $hr_travel_band_id
 * @property string $per_diem
 * @property string $hotel_cap
 * @property bool $is_example
 */
class HrTravelRate extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'hr_travel_zone_id' => 'integer',
            'hr_travel_band_id' => 'integer',
            'per_diem' => 'decimal:2',
            'hotel_cap' => 'decimal:2',
            'is_example' => 'boolean',
        ];
    }

    /** @return BelongsTo<HrTravelZone, $this> */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(HrTravelZone::class, 'hr_travel_zone_id');
    }

    /** @return BelongsTo<HrTravelBand, $this> */
    public function band(): BelongsTo
    {
        return $this->belongsTo(HrTravelBand::class, 'hr_travel_band_id');
    }
}
