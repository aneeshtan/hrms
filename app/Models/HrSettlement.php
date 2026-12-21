<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Database\Factories\HrSettlementFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The final settlement of one separation: the lines HR worked out and may correct while it is a draft, and the totals.
 * Once a second person finalises it, it never changes again. Every amount, and the lines themselves, are encrypted.
 *
 * @property int $hr_separation_id
 * @property int $user_id
 * @property string $status
 * @property string $country
 * @property string $currency
 * @property CarbonImmutable $joined_on
 * @property CarbonImmutable $left_on
 * @property float $service_years
 * @property string|null $basic
 * @property string|null $gross
 * @property string|null $lines
 * @property string|null $total_earnings
 * @property string|null $total_deductions
 * @property string|null $net
 * @property array<string, mixed>|null $rules
 * @property string|null $reference
 * @property int|null $prepared_by
 * @property int|null $finalised_by
 * @property CarbonImmutable|null $finalised_at
 */
class HrSettlement extends Model
{
    /** @use HasFactory<HrSettlementFactory> */
    use HasFactory;

    public const DRAFT = 'draft';

    public const FINALISED = 'finalised';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'hr_separation_id' => 'integer',
            'user_id' => 'integer',
            'joined_on' => 'immutable_date',
            'left_on' => 'immutable_date',
            'service_years' => 'float',
            'basic' => Vaulted::class,
            'gross' => Vaulted::class,
            'lines' => Vaulted::class,
            'total_earnings' => Vaulted::class,
            'total_deductions' => Vaulted::class,
            'net' => Vaulted::class,
            'rules' => 'array',
            'prepared_by' => 'integer',
            'finalised_by' => 'integer',
            'finalised_at' => 'immutable_datetime',
        ];
    }

    public function isFinal(): bool
    {
        return $this->status === self::FINALISED;
    }

    /**
     * The lines of the settlement, in order.
     *
     * @return list<array{key: string, label: string, days: float|null, rate: float|null, amount: float, working: string}>
     */
    public function lineItems(): array
    {
        return array_values((array) json_decode((string) ($this->lines ?? '[]'), true));
    }

    /** @return BelongsTo<HrSeparation, $this> */
    public function separation(): BelongsTo
    {
        return $this->belongsTo(HrSeparation::class, 'hr_separation_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    /** @return BelongsTo<User, $this> */
    public function finaliser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalised_by');
    }
}
