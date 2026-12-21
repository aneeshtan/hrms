<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Database\Factories\HrLoanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A loan or salary advance to a person, paid back by instalments that payroll runs take from their pay from a month
 * on. HR records it and a second person approves it. It can be settled early, through the next run or in cash (cash
 * also needs a second person). The amounts are encrypted.
 *
 * @property int $user_id
 * @property int|null $company_id
 * @property string $kind
 * @property string $currency
 * @property string $amount
 * @property int $instalments
 * @property CarbonImmutable $starts_on
 * @property string|null $reason
 * @property string $status
 * @property bool $settle_next_run
 * @property int|null $prepared_by
 * @property int|null $approved_by
 * @property CarbonImmutable|null $approved_at
 * @property string|null $cash_settled
 * @property int|null $settlement_by
 * @property int|null $settled_by
 * @property CarbonImmutable|null $settled_at
 * @property string|null $note
 */
class HrLoan extends Model
{
    /** @use HasFactory<HrLoanFactory> */
    use HasFactory;

    public const KINDS = ['loan' => 'Loan', 'advance' => 'Salary advance'];

    public const PROPOSED = 'proposed';

    public const ACTIVE = 'active';

    public const SETTLING = 'settling';

    public const SETTLED = 'settled';

    public const DECLINED = 'declined';

    public const STATUSES = [
        self::PROPOSED => 'Waiting for approval',
        self::ACTIVE => 'Being repaid',
        self::SETTLING => 'Cash settlement to confirm',
        self::SETTLED => 'Settled',
        self::DECLINED => 'Declined',
    ];

    public const PILLS = [self::PROPOSED => 'pill-amber', self::ACTIVE => 'pill-blue', self::SETTLING => 'pill-amber', self::SETTLED => 'pill-green', self::DECLINED => 'pill-gray'];

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['kind' => 'loan', 'status' => self::PROPOSED, 'settle_next_run' => false, 'instalments' => 1];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'company_id' => 'integer',
            'amount' => Vaulted::class,
            'instalments' => 'integer',
            'starts_on' => 'immutable_date',
            'settle_next_run' => 'boolean',
            'prepared_by' => 'integer',
            'approved_by' => 'integer',
            'approved_at' => 'immutable_datetime',
            'cash_settled' => Vaulted::class,
            'settlement_by' => 'integer',
            'settled_by' => 'integer',
            'settled_at' => 'immutable_datetime',
        ];
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? 'Loan';
    }

    /** The amount lent in cents. */
    public function amountCents(): int
    {
        return (int) round((float) $this->amount * 100);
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
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return HasMany<HrLoanRecovery, $this> */
    public function recoveries(): HasMany
    {
        return $this->hasMany(HrLoanRecovery::class, 'loan_id');
    }
}
