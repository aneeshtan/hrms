<?php

namespace App\Models;

use App\Hr\Access\HrScopes;
use Database\Factories\HrCompanyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A company of the group, or a branch of one. It carries what differs by country: the currency people are paid in,
 * the working week, whether leave is counted in working or calendar days, and its own run of employee numbers.
 *
 * @property string $name
 * @property string $kind
 * @property int|null $parent_id
 * @property string $country
 * @property string|null $city
 * @property string $currency
 * @property string $work_pattern
 * @property string $leave_counting
 * @property string|null $timezone
 * @property string|null $employee_no_prefix
 * @property int $employee_no_next
 * @property string $status
 * @property bool $is_active
 * @property bool $payroll_engine
 * @property string|null $wps_employer_id
 * @property string|null $wps_bank_code
 */
class HrCompany extends Model
{
    /** @use HasFactory<HrCompanyFactory> */
    use HasFactory;

    public const KINDS = ['company' => 'Company', 'branch' => 'Branch'];

    /** The working week, by the days worked. */
    public const WORK_PATTERNS = ['mon_fri' => 'Monday to Friday', 'mon_sat' => 'Monday to Saturday', 'sun_thu' => 'Sunday to Thursday'];

    /** Whether a week of leave uses the working days in it or all seven. */
    public const LEAVE_COUNTING = ['working' => 'Working days', 'calendar' => 'Calendar days'];

    public const DRAFT = 'draft';

    public const CONFIRMED = 'confirmed';

    public const STATUSES = [self::DRAFT => 'Draft', self::CONFIRMED => 'Confirmed'];

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'kind' => 'company',
        'currency' => 'USD',
        'work_pattern' => 'mon_fri',
        'leave_counting' => 'working',
        'employee_no_next' => 1,
        'status' => self::DRAFT,
        'is_active' => true,
        'payroll_engine' => false,
    ];

    /** A company added, moved or closed changes which people a country or company grant reaches. */
    protected static function booted(): void
    {
        $forget = static fn () => app(HrScopes::class)->forget();

        static::saved($forget);
        static::deleted($forget);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'parent_id' => 'integer',
            'employee_no_next' => 'integer',
            'is_active' => 'boolean',
            'payroll_engine' => 'boolean',
        ];
    }

    public function isConfirmed(): bool
    {
        return $this->status === self::CONFIRMED;
    }

    /** @return BelongsTo<HrCompany, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<HrCompany, $this> */
    public function branches(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return HasMany<HrCostCentre, $this> */
    public function costCentres(): HasMany
    {
        return $this->hasMany(HrCostCentre::class, 'company_id');
    }

    /** @return HasMany<EmployeeProfile, $this> */
    public function employeeProfiles(): HasMany
    {
        return $this->hasMany(EmployeeProfile::class, 'company_id');
    }
}
