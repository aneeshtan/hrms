<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Demo\HrmsDemo;
use App\Hr\Integrations\HostResolver;
use App\Hr\Integrations\WebhookEvents;
use App\Hr\Integrations\WebhookSigner;
use App\Hr\LeaveDesk;
use App\Hr\LeaveStatus;
use App\Jobs\Hr\DeliverWebhook;
use App\Models\EmployeeMovement;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrPayrollRun;
use App\Models\HrWebhookDelivery;
use App\Models\HrWebhookEndpoint;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use Tests\TestCase;

/**
 * HR events reach the endpoints that chose them, signed, from the places HR already saves things; an endpoint limited
 * to one company hears only about it; a failing endpoint never stops the HR action and is marked failing after its
 * last try; nothing is sent from the HRMS demo, or to an address that turned private.
 */
class HrWebhooksTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $oman;

    private User $inGulf;

    private User $inOman;

    private User $groupHr;

    /** @var list<string> */
    private array $answer = ['93.184.216.34'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-03-10 06:00:00', 'UTC'));
        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);
        $this->groupHr = User::factory()->role(Role::HumanResources)->create();
        $this->inGulf = $this->staffIn($this->gulf);
        $this->inOman = $this->staffIn($this->oman);
        $answer = &$this->answer;
        $this->app->instance(HostResolver::class, new class($answer) extends HostResolver
        {
            /** @param  list<string>  $answer */
            public function __construct(private array &$answer) {}

            public function resolve(string $host): array
            {
                return $this->answer;
            }
        });
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(HrmsDemo::class, 'active'))->setValue(null, false);

        parent::tearDown();
    }

    public function test_an_approved_leave_is_sent_signed_to_the_endpoints_that_chose_it(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('ok', 200)]);
        $endpoint = HrWebhookEndpoint::factory()->events([WebhookEvents::LEAVE_APPROVED])->create();
        HrWebhookEndpoint::factory()->events([WebhookEvents::PERSON_LEFT])->create(['url' => 'https://other.example.com/x']);
        $leave = LeaveRequest::factory()->create(['user_id' => $this->inGulf->id, 'reason' => 'SAMPLE private reason']);

        app(LeaveDesk::class)->decide($leave, $this->groupHr, true);

        Http::assertSentCount(1);
        Http::assertSent(function (ClientRequest $request) use ($endpoint, $leave): bool {
            $body = $request->body();
            $payload = json_decode($body, true);

            return $request->url() === 'https://hooks.example.com/hr'
                && $request->hasHeader('X-HR-Event', 'leave.approved')
                && WebhookSigner::verify($endpoint->secret, $request->header(WebhookSigner::HEADER)[0], $body, now()->getTimestamp())
                && ! WebhookSigner::verify('whsec_wrong', $request->header(WebhookSigner::HEADER)[0], $body, now()->getTimestamp())
                && $payload['event'] === 'leave.approved'
                && $payload['data']['leave_request_id'] === $leave->id
                && ! str_contains($body, 'SAMPLE private reason');
        });

        $delivery = HrWebhookDelivery::query()->sole();
        $this->assertSame(HrWebhookDelivery::DELIVERED, $delivery->status);
        $this->assertSame(200, $delivery->response_code);
        $this->assertSame(1, $delivery->attempts);
        $this->assertNotNull($endpoint->fresh()->last_success_at);
    }

    public function test_a_signature_older_than_five_minutes_or_changed_is_refused(): void
    {
        $header = WebhookSigner::header('whsec_x', 1_800_000_000, '{"a":1}');

        $this->assertTrue(WebhookSigner::verify('whsec_x', $header, '{"a":1}', 1_800_000_100));
        $this->assertFalse(WebhookSigner::verify('whsec_x', $header, '{"a":2}', 1_800_000_100));
        $this->assertFalse(WebhookSigner::verify('whsec_x', $header, '{"a":1}', 1_800_000_301));
        $this->assertSame(hash_hmac('sha256', '1800000000.{"a":1}', 'whsec_x'), explode('v1=', $header)[1]);
    }

    public function test_an_endpoint_limited_to_one_company_hears_only_about_it(): void
    {
        Http::fake(['*' => Http::response('', 204)]);
        HrWebhookEndpoint::factory()->company($this->gulf)->events([WebhookEvents::LEAVE_APPROVED, WebhookEvents::PERSON_LEFT])->create();

        app(LeaveDesk::class)->decide(LeaveRequest::factory()->create(['user_id' => $this->inOman->id]), $this->groupHr, true);
        $this->inOman->employeeProfile->update(['left_on' => '2027-03-31']);
        Http::assertNothingSent();

        $this->inGulf->employeeProfile->update(['left_on' => '2027-03-31']);
        Http::assertSent(fn (ClientRequest $request): bool => $request['event'] === 'person.left' && $request['data']['person_id'] === $this->inGulf->id);
        Http::assertSentCount(1);
    }

    public function test_events_start_where_hr_already_saves_things(): void
    {
        Queue::fake();
        HrWebhookEndpoint::factory()->create();

        $newcomer = User::factory()->role(Role::Employee)->create();
        User::factory()->role(Role::MachineService)->create();
        $newcomer->forceFill(['last_login_at' => now()])->save();
        $newcomer->update(['name' => 'SAMPLE Renamed']);
        $leave = LeaveRequest::factory()->approved()->create(['user_id' => $this->inGulf->id]);
        $leave->update(['status' => LeaveStatus::Cancelled]);
        EmployeeMovement::factory()->create(['user_id' => $this->inGulf->id])->update(['status' => EmployeeMovement::APPLIED]);
        $run = HrPayrollRun::factory()->create(['company_id' => $this->gulf->id]);
        $run->update(['status' => HrPayrollRun::CHECKED]);

        $events = HrWebhookDelivery::query()->orderBy('id')->pluck('event')->all();
        $this->assertSame([
            WebhookEvents::PERSON_CREATED,
            WebhookEvents::PERSON_UPDATED,
            WebhookEvents::LEAVE_APPROVED,
            WebhookEvents::LEAVE_CANCELLED,
            WebhookEvents::MOVEMENT_APPLIED,
            WebhookEvents::PAYROLL_RUN_APPROVED,
        ], $events);
        Queue::assertPushed(DeliverWebhook::class, 6);
        Queue::assertPushedOn(WebhookEvents::QUEUE, DeliverWebhook::class);
    }

    public function test_a_failing_endpoint_never_fails_the_hr_action_and_is_marked_failing_after_the_last_try(): void
    {
        Http::fake(['*' => Http::response('Internal error <b>stack trace</b> '.str_repeat('x', 500), 500)]);
        $endpoint = HrWebhookEndpoint::factory()->events([WebhookEvents::LEAVE_APPROVED])->create();
        $leave = LeaveRequest::factory()->create(['user_id' => $this->inGulf->id]);

        app(LeaveDesk::class)->decide($leave, $this->groupHr, true);

        $this->assertSame(LeaveStatus::Approved, $leave->fresh()->status);
        $delivery = HrWebhookDelivery::query()->sole();
        $this->assertSame(HrWebhookDelivery::PENDING, $delivery->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertSame(500, $delivery->response_code);
        $this->assertLessThanOrEqual(200, mb_strlen((string) $delivery->response_excerpt));
        $this->assertTrue($delivery->next_attempt_at->equalTo(now()->addSeconds(DeliverWebhook::BACKOFF[0])));
        $this->assertFalse($endpoint->fresh()->isFailing());

        for ($try = 2; $try <= DeliverWebhook::MAX_ATTEMPTS; $try++) {
            app()->call([new DeliverWebhook($delivery->id), 'handle']);
        }

        $delivery->refresh();
        $this->assertSame(HrWebhookDelivery::FAILED, $delivery->status);
        $this->assertSame(DeliverWebhook::MAX_ATTEMPTS, $delivery->attempts);
        $this->assertNull($delivery->next_attempt_at);
        $this->assertTrue($endpoint->fresh()->isFailing());

        app()->call([new DeliverWebhook($delivery->id), 'handle']);
        $this->assertSame(DeliverWebhook::MAX_ATTEMPTS, $delivery->fresh()->attempts);
    }

    public function test_an_unreachable_endpoint_never_fails_the_hr_action(): void
    {
        Http::fake(fn () => throw new ConnectionException('refused'));
        HrWebhookEndpoint::factory()->events([WebhookEvents::PAYROLL_RUN_APPROVED])->create();
        $run = HrPayrollRun::factory()->create(['company_id' => $this->gulf->id, 'status' => HrPayrollRun::DRAFT, 'prepared_by' => $this->inGulf->id]);

        $run->update(['status' => HrPayrollRun::CHECKED]);

        $this->assertSame(HrPayrollRun::CHECKED, $run->fresh()->status);
        $this->assertSame('Could not connect: ConnectionException', HrWebhookDelivery::query()->sole()->last_error);
    }

    public function test_a_success_clears_the_failing_mark(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $endpoint = HrWebhookEndpoint::factory()->create();
        $endpoint->forceFill(['failing_since' => now()->subDay(), 'consecutive_failures' => 3])->save();

        app(WebhookEvents::class)->sendTest($endpoint);

        $this->assertFalse($endpoint->fresh()->isFailing());
        $this->assertSame(0, $endpoint->fresh()->consecutive_failures);
        $this->assertSame(WebhookEvents::TEST, HrWebhookDelivery::query()->sole()->event);
    }

    public function test_an_address_that_now_points_inside_is_not_called(): void
    {
        Http::fake();
        $endpoint = HrWebhookEndpoint::factory()->create();
        $this->answer = ['169.254.169.254'];

        app(WebhookEvents::class)->sendTest($endpoint);

        Http::assertNothingSent();
        $this->assertStringContainsString('public internet', (string) HrWebhookDelivery::query()->sole()->last_error);
    }

    public function test_nothing_is_sent_from_the_demo(): void
    {
        Http::fake();
        $endpoint = HrWebhookEndpoint::factory()->create();
        (new ReflectionProperty(HrmsDemo::class, 'active'))->setValue(null, true);

        app(LeaveDesk::class)->decide(LeaveRequest::factory()->create(['user_id' => $this->inGulf->id]), $this->groupHr, true);
        $this->assertNull(app(WebhookEvents::class)->sendTest($endpoint));

        Http::assertNothingSent();
        $this->assertSame(0, HrWebhookDelivery::query()->count());
    }

    public function test_the_send_test_event_button_queues_a_delivery(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $endpoint = HrWebhookEndpoint::factory()->create();

        $this->actingAsStaff($this->groupHr)->post(route('hr.integrations.endpoints.test', $endpoint))->assertRedirect(route('hr.integrations.index'));
        $this->actingAsStaff($this->groupHr)->get(route('hr.integrations.index'))->assertOk()->assertSee('Delivered');

        Http::assertSent(fn (ClientRequest $request): bool => $request['event'] === WebhookEvents::TEST);
    }

    public function test_a_switched_off_endpoint_hears_nothing(): void
    {
        Http::fake();
        HrWebhookEndpoint::factory()->create(['is_active' => false]);

        app(LeaveDesk::class)->decide(LeaveRequest::factory()->create(['user_id' => $this->inGulf->id]), $this->groupHr, true);

        Http::assertNothingSent();
        $this->assertSame(0, HrWebhookDelivery::query()->count());
    }

    private function staffIn(HrCompany $company): User
    {
        $user = User::factory()->role(Role::Employee)->create();
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'joined_on' => '2024-01-01']);

        return $user->fresh();
    }
}
