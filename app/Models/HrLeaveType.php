<?php

namespace App\Models;

use Database\Factories\HrLeaveTypeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A kind of leave HR has entered for a country, a company or everyone. Staff are offered it only once it is
 * confirmed and active. A row whose key matches a built-in kind (annual, sick, ...) replaces that kind's rules for
 * the people it covers.
 *
 * @property string $key
 * @property string $label
 * @property string|null $country
 * @property int|null $company_id
 * @property string $counting
 * @property float|null $allowance_days
 * @property string $paid
 * @property bool $needs_balance
 * @property string|null $gender
 * @property int|null $min_service_months
 * @property float|null $max_days
 * @property bool $needs_attachment
 * @property float|null $attachment_over_days
 * @property bool $half_day_allowed
 * @property string $status
 * @property bool $is_active
 * @property bool $encashable
 * @property float|null $encash_max_days
 */
class HrLeaveType extends Model
{
    /** @use HasFactory<HrLeaveTypeFactory> */
    use HasFactory;

    public const DRAFT = 'draft';

    public const CONFIRMED = 'confirmed';

    public const STATUSES = [self::DRAFT => 'Draft', self::CONFIRMED => 'Confirmed'];

    /** How the days of a request are counted; "inherit" follows the person's company. */
    public const COUNTING = ['inherit' => 'As the company counts leave', 'working' => 'Working days', 'calendar' => 'Calendar days'];

    public const PAID = ['full' => 'Full pay', 'half' => 'Half pay', 'unpaid' => 'Unpaid'];

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'counting' => 'inherit',
        'paid' => 'full',
        'needs_balance' => false,
        'needs_attachment' => false,
        'half_day_allowed' => true,
        'status' => self::DRAFT,
        'is_active' => true,
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'allowance_days' => 'float',
            'needs_balance' => 'boolean',
            'min_service_months' => 'integer',
            'max_days' => 'float',
            'needs_attachment' => 'boolean',
            'attachment_over_days' => 'float',
            'half_day_allowed' => 'boolean',
            'is_active' => 'boolean',
            'encashable' => 'boolean',
            'encash_max_days' => 'float',
        ];
    }

    public function isConfirmed(): bool
    {
        return $this->status === self::CONFIRMED;
    }

    /** @return BelongsTo<HrCompany, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(HrCompany::class, 'company_id');
    }
}
