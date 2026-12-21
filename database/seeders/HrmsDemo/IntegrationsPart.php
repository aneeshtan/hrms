<?php

namespace Database\Seeders\HrmsDemo;

use App\Hr\Integrations\ApiClients;
use App\Hr\Integrations\WebhookEvents;
use App\Models\HrAccessGrant;
use App\Models\HrApiClient;
use App\Models\HrWebhookDelivery;
use App\Models\HrWebhookEndpoint;
use Illuminate\Support\Str;

/**
 * The Integrations page: a payroll provider reading the UAE companies, a group-wide ERP client that was revoked, and an
 * ERP endpoint with a short delivery log, one delivery of which took three tries. Their tokens are random
 * and never shown, and the demo never sends anything (App\Hr\Integrations\WebhookEvents).
 */
final class IntegrationsPart
{
    /** @var list<string> */
    public array $skipped = [];

    public function __construct(private readonly Demo $demo) {}

    public function run(): void
    {
        $chief = $this->demo->persona('chief');
        $today = $this->demo->today->setTime(9, 0);

        $payroll = new HrApiClient([
            'name' => 'SAMPLE Gulf payroll provider',
            'scopes' => [ApiClients::READ_PEOPLE, ApiClients::READ_PAYROLL_INPUTS, ApiClients::READ_ATTENDANCE, ApiClients::READ_LEAVE],
            'data_level' => HrAccessGrant::COUNTRY,
            'data_country' => 'AE',
            'expires_at' => $today->addYear(),
            'created_by' => $chief->id,
        ]);
        $payroll->forceFill(['token_hash' => hash('sha256', Str::random(64)), 'token_prefix' => ApiClients::TOKEN_START.Str::random(8), 'last_used_at' => $today->subHours(3), 'last_used_ip' => '203.0.113.24'])->save();

        $erp = new HrApiClient([
            'name' => 'SAMPLE Group ERP',
            'scopes' => [ApiClients::READ_PEOPLE, ApiClients::READ_ORGANISATION, ApiClients::READ_MOVEMENTS],
            'data_level' => HrAccessGrant::GROUP,
            'created_by' => $chief->id,
        ]);
        $erp->forceFill(['token_hash' => hash('sha256', Str::random(64)), 'token_prefix' => ApiClients::TOKEN_START.Str::random(8), 'revoked_at' => $today->subDays(12)])->save();

        $endpoint = new HrWebhookEndpoint([
            'name' => 'SAMPLE Group ERP events',
            'url' => 'https://erp.example.com/hr-events',
            'events' => [WebhookEvents::PERSON_CREATED, WebhookEvents::PERSON_UPDATED, WebhookEvents::PERSON_LEFT, WebhookEvents::MOVEMENT_APPLIED],
            'data_level' => HrAccessGrant::GROUP,
            'created_by' => $chief->id,
        ]);
        $endpoint->forceFill(['secret' => 'whsec_'.Str::random(40), 'is_active' => true, 'last_success_at' => $today->subHour()])->save();

        foreach ([
            [WebhookEvents::PERSON_UPDATED, HrWebhookDelivery::DELIVERED, 1, 200, null, 50],
            [WebhookEvents::MOVEMENT_APPLIED, HrWebhookDelivery::DELIVERED, 3, 200, null, 26],
            [WebhookEvents::PERSON_LEFT, HrWebhookDelivery::DELIVERED, 1, 204, null, 5],
            [WebhookEvents::PERSON_CREATED, HrWebhookDelivery::DELIVERED, 1, 200, null, 1],
        ] as [$event, $status, $attempts, $code, $error, $hoursAgo]) {
            $id = $this->demo->uuid();
            $delivery = new HrWebhookDelivery(['endpoint_id' => $endpoint->id, 'event_id' => $id, 'event' => $event, 'payload' => ['id' => $id, 'event' => $event, 'created_at' => $today->subHours($hoursAgo)->toIso8601String(), 'data' => []]]);
            $delivery->forceFill([
                'status' => $status, 'attempts' => $attempts, 'response_code' => $code, 'last_error' => $error,
                'delivered_at' => $today->subHours($hoursAgo), 'created_at' => $today->subHours($hoursAgo), 'updated_at' => $today->subHours($hoursAgo),
            ])->save();
        }
    }
}
