<?php

namespace App\Models;

use App\Casts\Vaulted;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's payroll inputs for a month: their monthly pay at month end, the days paid, unpaid days, overtime,
 * expenses, bonus, final settlement and one-off lines HR adds. Every amount, the working and the note are encrypted.
 *
 * @property int $run_id
 * @property int $user_id
 * @property int|null $cost_centre_id
 * @property string|null $employee_no
 * @property string $currency
 * @property string|null $basic
 * @property string|null $housing
 * @property string|null $transport
 * @property string|null $other
 * @property string|null $gross
 * @property int $days_in_month
 * @property string $days_paid
 * @property string $unpaid_days
 * @property string|null $overtime_hours
 * @property string|null $expenses
 * @property string|null $bonus
 * @property string|null $settlement
 * @property string|null $one_offs
 * @property string|null $overtime_bands
 * @property string|null $working
 * @property string|null $note
 * @property string|null $calculation
 * @property string|null $net_pay
 */
class HrPayrollRunLine extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'run_id' => 'integer',
            'user_id' => 'integer',
            'cost_centre_id' => 'integer',
            'basic' => Vaulted::class,
            'housing' => Vaulted::class,
            'transport' => Vaulted::class,
            'other' => Vaulted::class,
            'gross' => Vaulted::class,
            'days_in_month' => 'integer',
            'days_paid' => 'decimal:2',
            'unpaid_days' => 'decimal:2',
            'overtime_hours' => 'decimal:2',
            'expenses' => Vaulted::class,
            'bonus' => Vaulted::class,
            'settlement' => Vaulted::class,
            'one_offs' => Vaulted::class,
            'working' => Vaulted::class,
            'note' => Vaulted::class,
            'calculation' => Vaulted::class,
            'net_pay' => Vaulted::class,
        ];
    }

    /** An amount of the line as a number. */
    public function amount(string $field): float
    {
        return (float) ($this->{$field} ?? 0);
    }

    /**
     * The one-off allowances (above zero) and deductions (below zero) HR added.
     *
     * @return list<array{label: string, amount: float}>
     */
    public function oneOffItems(): array
    {
        return array_values((array) json_decode((string) ($this->one_offs ?? '[]'), true));
    }

    /**
     * Approved overtime split by rate band, when the company set overtime rates; empty when one rate pays it all.
     *
     * @return list<array{band: string, label: string, hours: float, rate: float}>
     */
    public function overtimeBands(): array
    {
        return array_values((array) json_decode((string) ($this->overtime_bands ?? '[]'), true));
    }

    /** The one-offs added together: allowances less deductions. */
    public function oneOffTotal(): float
    {
        return round(array_sum(array_map(fn (array $item): float => (float) $item['amount'], $this->oneOffItems())), 2);
    }

    /**
     * How each figure was reached, one sentence each.
     *
     * @return list<string>
     */
    public function workingSteps(): array
    {
        return array_values((array) json_decode((string) ($this->working ?? '[]'), true));
    }

    /**
     * The gross-to-net working of the line (App\Hr\Payroll\GrossToNet), or null when the company's payroll is not
     * worked out here.
     *
     * @return array<string, mixed>|null
     */
    public function calculationResult(): ?array
    {
        $result = json_decode((string) ($this->calculation ?? ''), true);

        return is_array($result) ? $result : null;
    }

    /** @return BelongsTo<HrPayrollRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(HrPayrollRun::class, 'run_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<HrCostCentre, $this> */
    public function costCentre(): BelongsTo
    {
        return $this->belongsTo(HrCostCentre::class, 'cost_centre_id');
    }
}
