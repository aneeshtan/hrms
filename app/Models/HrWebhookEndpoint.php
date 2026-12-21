<?php

namespace App\Models;

use App\Casts\Vaulted;
use App\Hr\Integrations\WebhookEvents;
use Carbon\CarbonImmutable;
use Database\Factories\HrWebhookEndpointFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An address outside the app told about HR events (App\Hr\Integrations\WebhookEndpoints). Each delivery is signed with
 * the endpoint's secret, which is encrypted because it is needed again to sign. An endpoint limited to one country or
 * company hears only about the people and payroll runs there. It is "failing" from the first delivery that ran out of
 * attempts until the next one that succeeds.
 *
 * @property int $id
 * @property string $name
 * @property string $url
 * @property string $secret
 * @property list<string> $events
 * @property string $data_level
 * @property string|null $data_country
 * @property int|null $data_company_id
 * @property bool $is_active
 * @property int $consecutive_failures
 * @property CarbonImmutable|null $failing_since
 * @property CarbonImmutable|null $last_success_at
 * @property int|null $created_by
 */
class HrWebhookEndpoint extends Model
{
    /** @use HasFactory<HrWebhookEndpointFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = ['name', 'url', 'events', 'data_level', 'data_country', 'data_company_id', 'created_by'];

    /** @var list<string> */
    protected $hidden = ['secret'];

    /** An endpoint added, changed or removed is heard from the next event on. */
    protected static function booted(): void
    {
        $forget = static fn () => app(WebhookEvents::class)->forget();
        static::saved($forget);
        static::deleted($forget);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'secret' => Vaulted::class,
            'events' => 'array',
            'data_company_id' => 'integer',
            'is_active' => 'boolean',
            'consecutive_failures' => 'integer',
            'failing_since' => 'immutable_datetime',
            'last_success_at' => 'immutable_datetime',
            'created_by' => 'integer',
        ];
    }

    public function listensTo(string $event): bool
    {
        return in_array($event, $this->events ?? [], true);
    }

    public function isFailing(): bool
    {
        return $this->failing_since !== null;
    }

    /** @return HasMany<HrWebhookDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(HrWebhookDelivery::class, 'endpoint_id');
    }

    /** @return BelongsTo<HrCompany, $this> */
    public function dataCompany(): BelongsTo
    {
        return $this->belongsTo(HrCompany::class, 'data_company_id');
    }
}
