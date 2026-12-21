<?php

namespace App\Models;

use Database\Factories\HrCostCentreFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A cost centre people's cost is booked to, for one company or shared by the group.
 *
 * @property int|null $company_id
 * @property string $code
 * @property string $name
 * @property string|null $gl_code
 * @property bool $is_active
 */
class HrCostCentre extends Model
{
    /** @use HasFactory<HrCostCentreFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['is_active' => true];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<HrCompany, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(HrCompany::class, 'company_id');
    }
}
