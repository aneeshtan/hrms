<?php

namespace App\Models;

use App\Casts\Vaulted;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's end-of-service gratuity and leave liability as at a month end, kept when HR takes the month-end
 * snapshot so the next month shows the movement. The amounts are encrypted.
 *
 * @property int $company_id
 * @property int $year
 * @property int $month
 * @property int $user_id
 * @property int|null $cost_centre_id
 * @property string $currency
 * @property float $service_years
 * @property float $leave_days
 * @property string|null $gratuity
 * @property string|null $leave
 * @property int|null $taken_by
 */
class HrProvisionSnapshot extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'year' => 'integer',
            'month' => 'integer',
            'user_id' => 'integer',
            'cost_centre_id' => 'integer',
            'service_years' => 'float',
            'leave_days' => 'float',
            'gratuity' => Vaulted::class,
            'leave' => Vaulted::class,
            'taken_by' => 'integer',
        ];
    }

    /** Gratuity and leave liability together. */
    public function total(): float
    {
        return round((float) $this->gratuity + (float) $this->leave, 2);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
