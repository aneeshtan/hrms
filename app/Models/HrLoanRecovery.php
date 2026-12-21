<?php

namespace App\Models;

use App\Casts\Vaulted;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An instalment of a loan taken by a payroll run. A run takes at most one instalment of a loan; working the run out
 * again replaces it. The amount is encrypted.
 *
 * @property int $loan_id
 * @property int $run_id
 * @property int $run_line_id
 * @property string $amount
 */
class HrLoanRecovery extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'loan_id' => 'integer',
            'run_id' => 'integer',
            'run_line_id' => 'integer',
            'amount' => Vaulted::class,
        ];
    }

    /** The instalment in cents. */
    public function cents(): int
    {
        return (int) round((float) $this->amount * 100);
    }

    /** @return BelongsTo<HrLoan, $this> */
    public function loan(): BelongsTo
    {
        return $this->belongsTo(HrLoan::class, 'loan_id');
    }

    /** @return BelongsTo<HrPayrollRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(HrPayrollRun::class, 'run_id');
    }
}
