<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrPayrollRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The payroll inputs of one company for one month, gathered for its external payroll provider. One person in HR
 * prepares it, someone else checks it, HR marks it sent to the provider and then locks it.
 *
 * @property int $company_id
 * @property int $year
 * @property int $month
 * @property string $status
 * @property int|null $prepared_by
 * @property int|null $checked_by
 * @property CarbonImmutable|null $checked_at
 * @property int|null $sent_by
 * @property CarbonImmutable|null $sent_at
 * @property string|null $sent_note
 * @property int|null $locked_by
 * @property CarbonImmutable|null $locked_at
 * @property int $off_cycle_no
 * @property string|null $title
 * @property CarbonImmutable|null $payslips_released_at
 */
class HrPayrollRun extends Model
{
    /** @use HasFactory<HrPayrollRunFactory> */
    use HasFactory;

    public const DRAFT = 'draft';

    public const CHECKED = 'checked';

    public const SENT = 'sent';

    public const LOCKED = 'locked';

    public const STATUSES = [
        self::DRAFT => 'Draft',
        self::CHECKED => 'Checked',
        self::SENT => 'Sent to provider',
        self::LOCKED => 'Locked',
    ];

    public const PILLS = [self::DRAFT => 'pill-amber', self::CHECKED => 'pill-blue', self::SENT => 'pill-green', self::LOCKED => 'pill-gray'];

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::DRAFT, 'off_cycle_no' => 0];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'year' => 'integer',
            'month' => 'integer',
            'include_branches' => 'boolean',
            'prepared_by' => 'integer',
            'checked_by' => 'integer',
            'checked_at' => 'immutable_datetime',
            'sent_by' => 'integer',
            'sent_at' => 'immutable_datetime',
            'locked_by' => 'integer',
            'locked_at' => 'immutable_datetime',
            'off_cycle_no' => 'integer',
            'payslips_released_at' => 'immutable_datetime',
        ];
    }

    /** The first day of the run's month. */
    public function monthStart(): CarbonImmutable
    {
        return CarbonImmutable::create($this->year, $this->month, 1);
    }

    /** The last day of the run's month. */
    public function monthEnd(): CarbonImmutable
    {
        return $this->monthStart()->endOfMonth()->startOfDay();
    }

    /** The month in words, e.g. "March 2027"; an off-cycle run adds its number and title. */
    public function period(): string
    {
        $month = $this->monthStart()->format('F Y');

        return $this->isOffCycle() ? $month.', off-cycle '.$this->off_cycle_no.($this->title ? ' ('.$this->title.')' : '') : $month;
    }

    /** Whether this is a one-off run for chosen people beside the month's own run. */
    public function isOffCycle(): bool
    {
        return (int) $this->off_cycle_no > 0;
    }

    /** Whether the run has been approved by a second person: checked, sent or locked. Bank files exist from then on. */
    public function isApproved(): bool
    {
        return in_array($this->status, [self::CHECKED, self::SENT, self::LOCKED], true);
    }

    /** Whether the run is paid and no longer changes: sent or locked. Payslips are released from then on. */
    public function isFinal(): bool
    {
        return in_array($this->status, [self::SENT, self::LOCKED], true);
    }

    /** Whether lines may still change: a draft or a checked run, not one sent or locked. */
    public function isOpen(): bool
    {
        return in_array($this->status, [self::DRAFT, self::CHECKED], true);
    }

    /** @return BelongsTo<HrCompany, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(HrCompany::class, 'company_id');
    }

    /** @return HasMany<HrPayrollRunLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(HrPayrollRunLine::class, 'run_id');
    }

    /** @return BelongsTo<User, $this> */
    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    /** @return BelongsTo<User, $this> */
    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /** @return BelongsTo<User, $this> */
    public function locker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }
}
