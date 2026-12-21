<?php

namespace App\Models;

use Database\Factories\HrClockSiteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where people of a company or branch may clock in from their phone: a point on the map and a radius in metres. HR
 * turns clock-in on per company; "anywhere" lets everyone of the company clock in without the boundary (field staff).
 * A branch without its own site follows its company's.
 *
 * @property int $company_id
 * @property bool $enabled
 * @property string|null $latitude
 * @property string|null $longitude
 * @property int $radius_m
 * @property bool $anywhere
 */
class HrClockSite extends Model
{
    /** @use HasFactory<HrClockSiteFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['enabled' => false, 'radius_m' => 150, 'anywhere' => false];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'enabled' => 'boolean',
            'radius_m' => 'integer',
            'anywhere' => 'boolean',
        ];
    }

    /** @return BelongsTo<HrCompany, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(HrCompany::class, 'company_id');
    }

    /** Whether a boundary is set: a point on the map. */
    public function hasBoundary(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }
}
