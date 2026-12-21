<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Database\Factories\HrLinkFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One link between this install and another install of the HR system (App\Hr\Links). `side` is what THIS install is
 * on the link: the head office (the other install is a subsidiary reporting to it) or a subsidiary (the other install
 * is its head office). Both installs keep a row with the same link key and the same secret, which signs every call
 * and is encrypted because it is needed again to sign. The sharing switches belong to the subsidiary: on its own row
 * they are its choices, on the head office's row they are a copy reported with each sync. "Accept pay" belongs to the
 * head office in the same way.
 *
 * @property int $id
 * @property string $link_key
 * @property string $side
 * @property string $remote_name
 * @property string $remote_url
 * @property string $remote_install_id
 * @property string $secret
 * @property string|null $previous_secret
 * @property CarbonImmutable|null $previous_secret_until
 * @property string $status
 * @property string|null $paused_by
 * @property bool $share_org
 * @property bool $share_directory
 * @property bool $share_leave
 * @property bool $share_pay
 * @property bool $accept_pay
 * @property int|null $pay_requested_by
 * @property CarbonImmutable|null $pay_requested_at
 * @property array<string, string>|null $cursors
 * @property list<array{install_id: string, name: string}>|null $siblings
 * @property CarbonImmutable|null $last_contact_at
 * @property CarbonImmutable|null $last_sync_at
 * @property CarbonImmutable|null $last_full_sync_at
 * @property string|null $last_error
 * @property CarbonImmutable|null $ended_at
 * @property bool $data_kept
 * @property int|null $created_by
 */
class HrLink extends Model
{
    /** @use HasFactory<HrLinkFactory> */
    use HasFactory;

    public const HEAD_OFFICE = 'head_office';

    public const SUBSIDIARY = 'subsidiary';

    public const SIDES = [self::HEAD_OFFICE => 'Head office', self::SUBSIDIARY => 'Subsidiary'];

    public const CONNECTED = 'connected';

    public const PAUSED = 'paused';

    public const ENDED = 'ended';

    /** Who paused a paused link: this install or the other one. */
    public const PAUSED_HERE = 'here';

    public const PAUSED_THERE = 'there';

    /** The sharing switches, by column, with what each one sends. */
    public const SWITCHES = [
        'share_org' => 'Organisation and figures',
        'share_directory' => 'People directory',
        'share_leave' => 'Leave and attendance',
        'share_pay' => 'Pay',
    ];

    /** @var list<string> */
    protected $fillable = ['link_key', 'side', 'remote_name', 'remote_url', 'remote_install_id', 'created_by'];

    /** @var list<string> */
    protected $hidden = ['secret', 'previous_secret'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::CONNECTED];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'secret' => Vaulted::class,
            'previous_secret' => Vaulted::class,
            'previous_secret_until' => 'immutable_datetime',
            'share_org' => 'boolean',
            'share_directory' => 'boolean',
            'share_leave' => 'boolean',
            'share_pay' => 'boolean',
            'accept_pay' => 'boolean',
            'pay_requested_by' => 'integer',
            'pay_requested_at' => 'immutable_datetime',
            'cursors' => 'array',
            'siblings' => 'array',
            'last_contact_at' => 'immutable_datetime',
            'last_sync_at' => 'immutable_datetime',
            'last_full_sync_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'data_kept' => 'boolean',
            'created_by' => 'integer',
        ];
    }

    public function isHeadOffice(): bool
    {
        return $this->side === self::HEAD_OFFICE;
    }

    public function isSubsidiary(): bool
    {
        return $this->side === self::SUBSIDIARY;
    }

    public function isConnected(): bool
    {
        return $this->status === self::CONNECTED;
    }

    public function isEnded(): bool
    {
        return $this->status === self::ENDED;
    }

    /** What the other install is to this one, in words. */
    public function remoteRole(): string
    {
        return $this->isHeadOffice() ? 'Subsidiary' : 'Head office';
    }

    /** Whether pay crosses this link: the subsidiary shares it and the head office accepts it. */
    public function payAgreed(): bool
    {
        return $this->share_pay && $this->accept_pay;
    }

    /** The secrets a call on this link may be signed with: the current one, and the one before for a short while. */
    public function verifyingSecrets(): array
    {
        $secrets = [$this->secret];

        if ($this->previous_secret !== null && $this->previous_secret_until !== null && $this->previous_secret_until->isFuture()) {
            $secrets[] = $this->previous_secret;
        }

        return $secrets;
    }

    /** @return HasMany<HrLinkSyncLog, $this> */
    public function syncLogs(): HasMany
    {
        return $this->hasMany(HrLinkSyncLog::class, 'link_id');
    }
}
