<?php

namespace App\Models;

use App\Hr\Access\HrScopes;
use Database\Factories\HrAccessGrantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One slice of the group a person looks after for HR: the whole group, a country, or a company with its branches.
 * "hr" lets them do HR work there; "viewer" lets them read it (a country or general manager). Pay is shown only when
 * the grant says so.
 *
 * @property int $user_id
 * @property string $capability
 * @property string $level
 * @property string|null $country
 * @property int|null $company_id
 * @property bool $sees_pay
 * @property int|null $created_by
 */
class HrAccessGrant extends Model
{
    /** @use HasFactory<HrAccessGrantFactory> */
    use HasFactory;

    public const HR = 'hr';

    public const VIEWER = 'viewer';

    public const CAPABILITIES = [self::HR => 'HR (manages)', self::VIEWER => 'Manager (reads only)'];

    public const GROUP = 'group';

    public const COUNTRY = 'country';

    public const COMPANY = 'company';

    public const LEVELS = [self::GROUP => 'Whole group', self::COUNTRY => 'One country', self::COMPANY => 'One company or branch'];

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'capability' => self::HR,
        'sees_pay' => false,
    ];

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
            'user_id' => 'integer',
            'company_id' => 'integer',
            'sees_pay' => 'boolean',
            'created_by' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<HrCompany, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(HrCompany::class, 'company_id');
    }
}
