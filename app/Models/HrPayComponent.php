<?php

namespace App\Models;

use Database\Factories\HrPayComponentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One part of pay a company works with: an earning, a deduction or a cost the employer pays on top. It is a fixed
 * amount kept on each person's pay, a percentage of basic or of gross pay, or for overtime a multiple of the hourly
 * basic rate; it comes every month or once; and for the Wage Protection System it counts as fixed or variable income.
 * A component with a system key is one the payroll engine fills in itself (basic, unpaid leave, a loan instalment).
 *
 * @property int $company_id
 * @property string $code
 * @property string $name
 * @property string $kind
 * @property string $method
 * @property string|null $rate
 * @property string $recurrence
 * @property string $wps_part
 * @property string|null $system_key
 * @property int $sort_order
 * @property bool $is_active
 */
class HrPayComponent extends Model
{
    /** @use HasFactory<HrPayComponentFactory> */
    use HasFactory;

    public const EARNING = 'earning';

    public const DEDUCTION = 'deduction';

    public const EMPLOYER = 'employer';

    public const KINDS = [self::EARNING => 'Earning', self::DEDUCTION => 'Deduction', self::EMPLOYER => 'Employer cost'];

    public const FIXED = 'fixed';

    public const PERCENT_OF_BASIC = 'pct_basic';

    public const PERCENT_OF_GROSS = 'pct_gross';

    public const HOURLY = 'hourly';

    public const METHODS = [
        self::FIXED => 'Fixed amount',
        self::PERCENT_OF_BASIC => 'Percentage of basic',
        self::PERCENT_OF_GROSS => 'Percentage of gross',
        self::HOURLY => 'Hours × hourly basic × rate',
    ];

    public const RECURRING = 'recurring';

    public const ONE_OFF = 'one_off';

    public const RECURRENCES = [self::RECURRING => 'Every month', self::ONE_OFF => 'One-off'];

    public const WPS_FIXED = 'fixed';

    public const WPS_VARIABLE = 'variable';

    public const WPS_PARTS = [self::WPS_FIXED => 'Fixed income', self::WPS_VARIABLE => 'Variable income'];

    /** The four parts of pay kept on the staff file (EmployeePay::PARTS), by their system key. */
    public const PAY_PARTS = ['basic', 'housing', 'transport', 'other'];

    public const SYSTEM_OVERTIME = 'overtime';

    public const SYSTEM_UNPAID = 'unpaid';

    public const SYSTEM_LOAN = 'loan';

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'method' => self::FIXED,
        'recurrence' => self::RECURRING,
        'wps_part' => self::WPS_FIXED,
        'sort_order' => 0,
        'is_active' => true,
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'rate' => 'decimal:4',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** Whether the amount of this component is kept on each person: a fixed, recurring part of their pay. */
    public function isPersonal(): bool
    {
        return $this->method === self::FIXED && $this->recurrence === self::RECURRING && $this->system_key === null;
    }

    /** Whether its amount comes from the four parts of pay on the staff file. */
    public function isPayPart(): bool
    {
        return in_array($this->system_key, self::PAY_PARTS, true);
    }

    /** How the amount is reached, in words. */
    public function describe(): string
    {
        return match ($this->method) {
            self::PERCENT_OF_BASIC => rtrim(rtrim((string) $this->rate, '0'), '.').'% of basic',
            self::PERCENT_OF_GROSS => rtrim(rtrim((string) $this->rate, '0'), '.').'% of gross',
            self::HOURLY => 'hours × basic ÷ 240 × '.rtrim(rtrim((string) $this->rate, '0'), '.'),
            default => $this->isPayPart() ? 'from the staff file' : 'fixed amount',
        };
    }

    /** @return BelongsTo<HrCompany, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(HrCompany::class, 'company_id');
    }
}
