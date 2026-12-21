<?php

namespace App\Hr\Integrations;

use App\Demo\HrmsDemo;
use App\Hr\Access\HrScopes;
use App\Jobs\Hr\DeliverWebhook;
use App\Models\HrWebhookDelivery;
use App\Models\HrWebhookEndpoint;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * The HR events an outside system can be told about, and how one is sent: a delivery row for every active endpoint
 * that chose the event and whose data limit covers it, then a queued job (DeliverWebhook) per delivery once the HR
 * change is saved. An event carries ids and dates only, never pay or private details: the receiver reads what it is
 * allowed to through the API.
 *
 * Sending an event can never stop or change the HR action that caused it: any error here is reported and dropped.
 * Inside the HRMS demo nothing is ever sent. The same event about the same record is sent once per request, so a
 * person saved twice in one form is one person.updated.
 */
#[Scoped]
class WebhookEvents
{
    public const PERSON_CREATED = 'person.created';

    public const PERSON_UPDATED = 'person.updated';

    public const PERSON_LEFT = 'person.left';

    public const LEAVE_APPROVED = 'leave.approved';

    public const LEAVE_CANCELLED = 'leave.cancelled';

    public const MOVEMENT_APPLIED = 'movement.applied';

    public const ATTENDANCE_IMPORTED = 'attendance.imported';

    public const PAYROLL_RUN_APPROVED = 'payroll.run.approved';

    /** The test event the Integrations page sends; it is never chosen as a subscription. */
    public const TEST = 'test';

    public const EVENTS = [
        self::PERSON_CREATED => 'A person was added',
        self::PERSON_UPDATED => 'A person\'s job details changed',
        self::PERSON_LEFT => 'A person left',
        self::LEAVE_APPROVED => 'Leave was approved',
        self::LEAVE_CANCELLED => 'Leave was cancelled',
        self::MOVEMENT_APPLIED => 'A transfer, promotion or other movement took effect',
        self::ATTENDANCE_IMPORTED => 'Attendance was imported',
        self::PAYROLL_RUN_APPROVED => 'A payroll run was checked and approved',
    ];

    public const QUEUE = 'hr-webhooks';

    /** @var array<string, true> Events already sent in this request, by event and record. */
    private array $fired = [];

    /** @var Collection<int, HrWebhookEndpoint>|null */
    private ?Collection $endpoints = null;

    public function __construct(private readonly HrScopes $scopes) {}

    /**
     * Sends an event to every endpoint that chose it.
     *
     * @param  array<string, mixed>  $data  Ids and dates the receiver needs, nothing private.
     * @param  int|list<int|null>|null  $companyIds  The company the event is about, or the companies (a transfer's old and
     *                                               new one: an endpoint covering either hears it); null for a person
     *                                               with no company, whom only whole-group endpoints hear about.
     * @param  bool  $toEveryLimit  For an event about no one in particular (an attendance import's counts), every
     *                              endpoint that chose it hears it, whatever its limit.
     * @param  string|null  $onceKey  The record the event is about, so it is sent once per request.
     */
    public function fire(string $event, array $data, int|array|null $companyIds = null, bool $toEveryLimit = false, ?string $onceKey = null): void
    {
        $companyIds = is_array($companyIds) ? array_values(array_unique($companyIds)) : [$companyIds];

        try {
            if (HrmsDemo::active() || ! isset(self::EVENTS[$event])) {
                return;
            }

            if ($onceKey !== null) {
                if (isset($this->fired[$event.'|'.$onceKey])) {
                    return;
                }

                $this->fired[$event.'|'.$onceKey] = true;
            }

            $endpoints = $this->activeEndpoints()->filter(fn (HrWebhookEndpoint $endpoint): bool => $endpoint->listensTo($event)
                && ($toEveryLimit || $this->covers($endpoint, $companyIds)));

            if ($endpoints->isEmpty()) {
                return;
            }

            $payload = self::payload($event, $data);

            foreach ($endpoints as $endpoint) {
                $this->queue($endpoint, $payload);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** Sends the test event to one endpoint, whatever it chose. Nothing is sent inside the HRMS demo. */
    public function sendTest(HrWebhookEndpoint $endpoint): ?HrWebhookDelivery
    {
        if (HrmsDemo::active()) {
            return null;
        }

        return $this->queue($endpoint, self::payload(self::TEST, ['message' => 'This is a test event from the HR integrations page.']));
    }

    /** Forgets the endpoints read in this request, after one is added or changed. */
    public function forget(): void
    {
        $this->endpoints = null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{id: string, event: string, created_at: string, data: array<string, mixed>}
     */
    public static function payload(string $event, array $data): array
    {
        return ['id' => (string) Str::uuid(), 'event' => $event, 'created_at' => now()->toIso8601String(), 'data' => $data];
    }

    /** @param  array{id: string, event: string, created_at: string, data: array<string, mixed>}  $payload */
    private function queue(HrWebhookEndpoint $endpoint, array $payload): HrWebhookDelivery
    {
        $delivery = HrWebhookDelivery::query()->create([
            'endpoint_id' => $endpoint->id,
            'event_id' => $payload['id'],
            'event' => $payload['event'],
            'payload' => $payload,
        ]);

        DeliverWebhook::dispatch($delivery->id)->afterCommit();

        return $delivery;
    }

    /** @param  list<int|null>  $companyIds */
    private function covers(HrWebhookEndpoint $endpoint, array $companyIds): bool
    {
        $scope = $this->scopes->ofLimit($endpoint->data_level, $endpoint->data_country, $endpoint->data_company_id);

        foreach ($companyIds as $companyId) {
            if ($scope->coversCompany($companyId)) {
                return true;
            }
        }

        return false;
    }

    /** @return Collection<int, HrWebhookEndpoint> */
    private function activeEndpoints(): Collection
    {
        return $this->endpoints ??= HrWebhookEndpoint::query()->where('is_active', true)->get();
    }
}
