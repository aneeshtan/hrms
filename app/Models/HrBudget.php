<?php

namespace App\Models;

use Database\Factories\HrBudgetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A year's headcount and staff cost budget for a company, or for one of its cost centres. Not personal, so plain.
 *
 * @property int $year
 * @property int $company_id
 * @property int|null $cost_centre_id
 * @property int $headcount
 * @property string $annual_cost
 * @property string $currency
 * @property int|null $updated_by
 */
class HrBudget extends Model
{
    /** @use HasFactory<HrBudgetFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'company_id' => 'integer',
            'cost_centre_id' => 'integer',
            'headcount' => 'integer',
            'annual_cost' => 'decimal:2',
            'updated_by' => 'integer',
        ];
    }

    /** @return BelongsTo<HrCompany, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(HrCompany::class, 'company_id');
    }

    /** @return BelongsTo<HrCostCentre, $this> */
    public function costCentre(): BelongsTo
    {
        return $this->belongsTo(HrCostCentre::class, 'cost_centre_id');
    }
}
