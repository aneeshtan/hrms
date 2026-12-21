<?php

namespace App\Hr\Integrations;

use App\Audit\AuditLogger;
use App\Models\HrWebhookEndpoint;
use App\Models\User;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The addresses HR events are sent to. HR for the whole group (or an administrator) adds one with the events it hears
 * and, optionally, one country or company it is limited to; the address must pass WebhookUrls. The signing secret is
 * shown once when the endpoint is added or its secret is replaced, and kept encrypted. Every change is in the audit
 * log, never the secret.
 */
final class WebhookEndpoints
{
    public const SECRET_START = 'whsec_';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly WebhookUrls $urls,
    ) {}

    /**
     * @param  list<string>  $events  A non-empty subset of WebhookEvents::EVENTS.
     * @param  array{level: string, country?: string|null, company_id?: int|null}  $limit
     * @return array{endpoint: HrWebhookEndpoint, secret: string}
     */
    public function register(string $name, string $url, array $events, array $limit, User $actor): array
    {
        $name = mb_substr(trim($name), 0, 120);

        if ($name === '') {
            throw new InvalidArgumentException('Give the endpoint a short name.');
        }

        $this->urls->check($url);
        $events = self::cleanEvents($events);
        $limit = ApiClients::cleanLimit($limit);
        $secret = self::newSecret();

        $endpoint = new HrWebhookEndpoint([
            'name' => $name,
            'url' => trim($url),
            'events' => $events,
            'data_level' => $limit['level'],
            'data_country' => $limit['country'],
            'data_company_id' => $limit['company_id'],
            'created_by' => $actor->id,
        ]);
        $endpoint->forceFill(['secret' => $secret, 'is_active' => true])->save();

        $this->audit->record('hr_webhook_endpoint_created', $actor, 'hr_webhook_endpoint', $endpoint->id, null, $this->facts($endpoint));

        return ['endpoint' => $endpoint, 'secret' => $secret];
    }

    /** A new signing secret; deliveries from now on are signed with it. */
    public function rotateSecret(HrWebhookEndpoint $endpoint, User $actor): string
    {
        $secret = self::newSecret();
        $endpoint->forceFill(['secret' => $secret])->save();
        $this->audit->record('hr_webhook_endpoint_secret_rotated', $actor, 'hr_webhook_endpoint', $endpoint->id, null, ['name' => $endpoint->name]);

        return $secret;
    }

    /** Switches sending on or off. Switching on clears the failing mark, so the next delivery decides afresh. */
    public function setActive(HrWebhookEndpoint $endpoint, bool $active, User $actor): void
    {
        if ($endpoint->is_active === $active) {
            return;
        }

        $endpoint->forceFill(['is_active' => $active] + ($active ? ['failing_since' => null, 'consecutive_failures' => 0] : []))->save();
        $this->audit->record($active ? 'hr_webhook_endpoint_enabled' : 'hr_webhook_endpoint_disabled', $actor, 'hr_webhook_endpoint', $endpoint->id, null, ['name' => $endpoint->name]);
    }

    /** Removes the endpoint and its delivery log. The audit log keeps its history. */
    public function remove(HrWebhookEndpoint $endpoint, User $actor): void
    {
        $this->audit->record('hr_webhook_endpoint_removed', $actor, 'hr_webhook_endpoint', $endpoint->id, $this->facts($endpoint), null);
        $endpoint->delete();
    }

    /**
     * @param  list<string>  $events
     * @return list<string>
     */
    private static function cleanEvents(array $events): array
    {
        $events = array_values(array_unique(array_map('strval', $events)));

        if ($events === [] || array_diff($events, array_keys(WebhookEvents::EVENTS)) !== []) {
            throw new InvalidArgumentException('Choose at least one of the listed events.');
        }

        return $events;
    }

    /** @return array<string, mixed> */
    private function facts(HrWebhookEndpoint $endpoint): array
    {
        return [
            'name' => $endpoint->name,
            'url' => Str::before($endpoint->url, '?'),
            'events' => $endpoint->events,
            'data_level' => $endpoint->data_level,
            'data_country' => $endpoint->data_country,
            'data_company_id' => $endpoint->data_company_id,
        ];
    }

    private static function newSecret(): string
    {
        return self::SECRET_START.Str::random(40);
    }
}
