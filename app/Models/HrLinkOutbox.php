<?php

namespace App\Models;

use App\Casts\VaultedJson;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A message to the other install of a link that must not be lost: a transfer offer or its answer, a pause, an end or
 * a request to erase (App\Jobs\Hr\DeliverLinkMessage). It is tried until delivered, with growing waits; its content
 * may name a person, so it is encrypted.
 *
 * @property int $id
 * @property int $link_id
 * @property string $kind
 * @property array<string, mixed> $payload
 * @property string $status
 * @property int $attempts
 * @property string|null $last_error
 * @property CarbonImmutable|null $next_attempt_at
 * @property CarbonImmutable|null $delivered_at
 */
class HrLinkOutbox extends Model
{
    public const PENDING = 'pending';

    public const DELIVERED = 'delivered';

    public const FAILED = 'failed';

    protected $table = 'hr_link_outbox';

    /** @var list<string> */
    protected $fillable = ['link_id', 'kind', 'payload'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::PENDING, 'attempts' => 0];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'link_id' => 'integer',
            'payload' => VaultedJson::class,
            'attempts' => 'integer',
            'next_attempt_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<HrLink, $this> */
    public function link(): BelongsTo
    {
        return $this->belongsTo(HrLink::class, 'link_id');
    }
}
