<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A kind of identity or work document HR keeps an expiry date for: everywhere (no country) or in one country. How
 * many days ahead its expiry is flagged, whether everyone it applies to must have one, and whether it is still used.
 *
 * @property string $code
 * @property string $label
 * @property string|null $country
 * @property int $alert_days
 * @property bool $is_mandatory
 * @property bool $is_active
 * @property int $sort_order
 */
class HrDocumentKind extends Model
{
    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['alert_days' => 60, 'is_mandatory' => false, 'is_active' => true, 'sort_order' => 0];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'alert_days' => 'integer',
            'is_mandatory' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}
