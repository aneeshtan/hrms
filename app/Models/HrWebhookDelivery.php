<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrWebhookDeliveryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One HR event on its way to one endpoint (App\Jobs\Hr\DeliverWebhook). The body is kept so every retry sends the same
 * bytes. Of the answer only the status code and a short excerpt are kept.
 *
 * @property int $id
 * @property int $endpoint_id
 * @property string $event_id
 * @property string $event
 * @property array<string, mixed> $payload
 * @property string $status
 * @property int $attempts
 * @property int|null $response_code
 * @property string|null $response_excerpt
 * @property string|null $last_error
 * @property CarbonImmutable|null $next_attempt_at
 * @property CarbonImmutable|null $delivered_at
 * @property CarbonImmutable $created_at
 */
class HrWebhookDelivery extends Model
{
    /** @use HasFactory<HrWebhookDeliveryFactory> */
    use HasFactory;

    public const PENDING = 'pending';

    public const DELIVERED = 'delivered';

    public const FAILED = 'failed';

    public const STATUSES = [self::PENDING => 'Waiting', self::DELIVERED => 'Delivered', self::FAILED => 'Failed'];

    public const PILLS = [self::PENDING => 'pill-amber', self::DELIVERED => 'pill-green', self::FAILED => 'pill-red'];

    /** @var list<string> */
    protected $fillable = ['endpoint_id', 'event_id', 'event', 'payload'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::PENDING, 'attempts' => 0];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'endpoint_id' => 'integer',
            'payload' => 'array',
            'attempts' => 'integer',
            'response_code' => 'integer',
            'next_attempt_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<HrWebhookEndpoint, $this> */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(HrWebhookEndpoint::class, 'endpoint_id');
    }
}
