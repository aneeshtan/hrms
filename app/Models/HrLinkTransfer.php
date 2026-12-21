<?php

namespace App\Models;

use App\Casts\VaultedJson;
use Carbon\CarbonImmutable;
use Database\Factories\HrLinkTransferFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person moving between linked installs (App\Hr\Links\LinkTransfers). The sender's row goes preparing (waiting for
 * a second person), sent, then accepted and completed, or declined. The receiver's row is waiting until HR for the
 * whole group accepts or declines it. A head office between two subsidiaries keeps a relay row.
 *
 * @property int $id
 * @property string $transfer_id
 * @property string $direction
 * @property int $link_id
 * @property int|null $relay_link_id
 * @property string|null $to_install_id
 * @property string $destination_name
 * @property string $origin_name
 * @property int|null $user_id
 * @property string $person_name
 * @property CarbonImmutable $effective_on
 * @property string $status
 * @property bool $pay_included
 * @property array<string, mixed>|null $payload
 * @property string|null $decline_reason
 * @property int|null $created_by
 * @property int|null $approved_by
 * @property CarbonImmutable|null $approved_at
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property int|null $created_user_id
 */
class HrLinkTransfer extends Model
{
    /** @use HasFactory<HrLinkTransferFactory> */
    use HasFactory;

    public const OUTGOING = 'outgoing';

    public const INCOMING = 'incoming';

    public const RELAY = 'relay';

    public const PREPARING = 'preparing';

    public const SENT = 'sent';

    public const WAITING = 'waiting';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const CANCELLED = 'cancelled';

    public const COMPLETED = 'completed';

    public const STATUSES = [
        self::PREPARING => 'Waiting for a second person',
        self::SENT => 'Sent, waiting for an answer',
        self::WAITING => 'Waiting for your decision',
        self::ACCEPTED => 'Accepted',
        self::DECLINED => 'Declined',
        self::CANCELLED => 'Cancelled',
        self::COMPLETED => 'Completed',
    ];

    /** @var list<string> */
    protected $fillable = ['transfer_id', 'direction', 'link_id', 'relay_link_id', 'to_install_id', 'destination_name', 'origin_name', 'user_id', 'person_name', 'effective_on', 'status', 'pay_included', 'payload', 'created_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'link_id' => 'integer',
            'relay_link_id' => 'integer',
            'user_id' => 'integer',
            'effective_on' => 'immutable_date',
            'pay_included' => 'boolean',
            'payload' => VaultedJson::class,
            'created_by' => 'integer',
            'approved_by' => 'integer',
            'approved_at' => 'immutable_datetime',
            'decided_by' => 'integer',
            'decided_at' => 'immutable_datetime',
            'created_user_id' => 'integer',
        ];
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst($this->status);
    }

    /** @return BelongsTo<HrLink, $this> */
    public function link(): BelongsTo
    {
        return $this->belongsTo(HrLink::class, 'link_id');
    }

    /** @return BelongsTo<User, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
