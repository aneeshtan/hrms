<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Database\Factories\EmployeePayFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person's monthly pay from a date on. A change of pay is a new row, so the rows together are the pay history.
 * Each amount is a decimal kept as encrypted text.
 *
 * @property int $user_id
 * @property CarbonImmutable $effective_on
 * @property string $currency
 * @property string|null $basic
 * @property string|null $housing
 * @property string|null $transport
 * @property string|null $other
 * @property string|null $reason
 * @property int|null $created_by
 */
class EmployeePay extends Model
{
    /** @use HasFactory<EmployeePayFactory> */
    use HasFactory;

    /** The parts of a month's pay, in the order they are shown. */
    public const PARTS = ['basic' => 'Basic', 'housing' => 'Housing', 'transport' => 'Transport', 'other' => 'Other'];

    protected $table = 'employee_pay';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'effective_on' => 'immutable_date',
            'basic' => Vaulted::class,
            'housing' => Vaulted::class,
            'transport' => Vaulted::class,
            'other' => Vaulted::class,
            'created_by' => 'integer',
        ];
    }

    /** One part of the month's pay as a number. */
    public function amount(string $part): float
    {
        return array_key_exists($part, self::PARTS) ? (float) $this->{$part} : 0.0;
    }

    /** The whole month's pay: basic, housing, transport and other together. */
    public function gross(): float
    {
        return round(array_sum(array_map($this->amount(...), array_keys(self::PARTS))), 2);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
