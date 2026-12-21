<?php

namespace Tests\Feature\Hr;

use App\Auth\MachineTokens;
use App\Auth\Role;
use App\Hr\Integrations\ApiClients;
use App\Hr\Integrations\HostResolver;
use App\Hr\Integrations\WebhookEvents;
use App\Models\AuditLog;
use App\Models\HrAccessGrant;
use App\Models\HrApiClient;
use App\Models\HrCompany;
use App\Models\HrWebhookEndpoint;
use App\Models\MachineApiToken;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * The Integrations page: only HR for the whole group and administrators open it; tokens and
 * secrets are shown once and never kept or logged; webhook addresses must be https on the public internet; the door
 * scanner's token can be issued and works on the attendance upload.
 */
class IntegrationsPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $groupHr;

    private HrCompany $gulf;

    /** @var array<string, list<string>> Host name => the addresses the fake lookup answers. */
    private array $dns = ['hooks.example.com' => ['93.184.216.34'], 'inside.example.com' => ['10.0.0.5'], 'mixed.example.com' => ['93.184.216.34', '127.0.0.1']];

    protected function setUp(): void
    {
        parent::setUp();

        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Group HR']);
        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $dns = &$this->dns;
        $this->app->instance(HostResolver::class, new class($dns) extends HostResolver
        {
            /** @param  array<string, list<string>>  $answers */
            public function __construct(private array &$answers) {}

            public function resolve(string $host): array
            {
                return filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->answers[$host] ?? []);
            }
        });
    }

    public function test_only_group_hr_and_administrators_open_the_page(): void
    {
        $companyHr = User::factory()->role(Role::HumanResources)->create();
        HrAccessGrant::factory()->holder($companyHr)->company($this->gulf)->create();
        $employee = User::factory()->role(Role::Employee)->create();
        $admin = User::factory()->role(Role::Administrator)->create();

        $this->actingAsStaff($this->groupHr)->get(route('hr.integrations.index'))->assertOk()->assertSee('API clients')->assertSee('Door scanner token');
        $this->actingAsStaff($admin)->get(route('hr.integrations.reference'))->assertOk()->assertSee('X-HR-Signature')->assertSee('hash_hmac');
        $this->actingAsStaff($companyHr)->get(route('hr.integrations.index'))->assertForbidden();
        $this->actingAsStaff($companyHr)->post(route('hr.integrations.clients.store'), $this->clientForm())->assertForbidden();
        $this->actingAsStaff($employee)->get(route('hr.integrations.index'))->assertForbidden();
        $this->assertSame(0, HrApiClient::query()->count());
    }

    public function test_the_page_is_listed_under_administration(): void
    {
        $companyHr = User::factory()->role(Role::HumanResources)->create();
        HrAccessGrant::factory()->holder($companyHr)->company($this->gulf)->create();

        $this->actingAsStaff($this->groupHr)->get(route('hr.index'))->assertOk()->assertSee(route('hr.integrations.index'), false);
        $this->actingAsStaff($companyHr)->get(route('hr.index'))->assertOk()->assertDontSee(route('hr.integrations.index'), false);
        $this->actingAsStaff($this->groupHr)->get(route('hr.integrations.index'))->assertOk();
    }

    public function test_a_client_token_is_shown_once_and_kept_only_as_a_hash(): void
    {
        Log::spy();
        $response = $this->actingAsStaff($this->groupHr)->post(route('hr.integrations.clients.store'), $this->clientForm(['data_level' => HrAccessGrant::COMPANY, 'data_company_id' => $this->gulf->id, 'days' => 30]))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        preg_match('/hrk_[A-Za-z0-9]{48}/', (string) $response->getContent(), $match);
        $this->assertNotEmpty($match);
        $client = HrApiClient::query()->sole();
        $this->assertSame(hash('sha256', $match[0]), $client->token_hash);
        $this->assertSame(['read:people', 'read:leave'], $client->scopes);
        $this->assertSame($this->gulf->id, $client->data_company_id);
        $this->assertNotNull($client->expires_at);

        $this->actingAsStaff($this->groupHr)->get(route('hr.integrations.index'))->assertOk()->assertDontSee($match[0])->assertSee($client->token_prefix);
        $this->assertStringNotContainsString($match[0], (string) json_encode(AuditLog::query()->get()->toArray()));
        $this->assertTrue(AuditLog::query()->where('action', 'hr_api_client_created')->where('user_id', $this->groupHr->id)->exists());
        Log::shouldNotHaveReceived('info');
    }

    public function test_rotate_and_revoke_are_audited_without_the_token(): void
    {
        $issued = app(ApiClients::class)->create('SAMPLE payroll', [ApiClients::READ_PEOPLE], ['level' => 'group'], null, $this->groupHr);

        $rotated = $this->actingAsStaff($this->groupHr)->post(route('hr.integrations.clients.rotate', $issued['client']))->assertOk();
        preg_match('/hrk_[A-Za-z0-9]{48}/', (string) $rotated->getContent(), $match);
        $this->assertNotSame($issued['plain'], $match[0]);
        $this->assertSame(hash('sha256', $match[0]), $issued['client']->fresh()->token_hash);

        $this->actingAsStaff($this->groupHr)->post(route('hr.integrations.clients.revoke', $issued['client']))->assertRedirect(route('hr.integrations.index'));
        $this->assertNotNull($issued['client']->fresh()->revoked_at);
        $this->actingAsStaff($this->groupHr)->post(route('hr.integrations.clients.rotate', $issued['client']))->assertSessionHasErrors('name');

        $log = (string) json_encode(AuditLog::query()->get()->toArray());
        $this->assertStringNotContainsString($issued['plain'], $log);
        $this->assertStringNotContainsString($match[0], $log);
        $this->assertSame(['hr_api_client_created', 'hr_api_client_rotated', 'hr_api_client_revoked'], AuditLog::query()->where('entity_type', 'hr_api_client')->orderBy('id')->pluck('action')->all());
    }

    public function test_client_forms_are_checked_strictly(): void
    {
        $this->actingAsStaff($this->groupHr)->post(route('hr.integrations.clients.store'), $this->clientForm(['scopes' => ['read:pay']]))->assertSessionHasErrors('scopes.0');
        $this->actingAsStaff($this->groupHr)->post(route('hr.integrations.clients.store'), $this->clientForm(['scopes' => []]))->assertSessionHasErrors('scopes');
        $this->actingAsStaff($this->groupHr)->post(route('hr.integrations.clients.store'), $this->clientForm(['data_level' => 'company']))->assertSessionHasErrors('data_company_id');
        $this->actingAsStaff($this->groupHr)->post(route('hr.integrations.clients.store'), $this->clientForm(['data_level' => 'country', 'data_country' => 'ZZ']))->assertSessionHasErrors('name');
        $this->actingAsStaff($this->groupHr)->post(route('hr.integrations.clients.store'), $this->clientForm(['token_hash' => str_repeat('a', 64), 'revoked_at' => null, 'days' => 5000]))->assertSessionHasErrors('days');
        $this->assertSame(0, HrApiClient::query()->count());
    }

    public function test_only_someone_who_sees_the_pay_can_give_a_client_payroll_inputs(): void
    {
        $noPay = User::factory()->role(Role::HumanResources)->create();
        HrAccessGrant::factory()->holder($noPay)->create();
        $gulfPay = User::factory()->role(Role::HumanResources)->create();
        HrAccessGrant::factory()->holder($gulfPay)->create();
        HrAccessGrant::factory()->holder($gulfPay)->company($this->gulf)->seesPay()->create();
        $payroll = ['scopes' => [ApiClients::READ_PAYROLL_INPUTS]];

        $this->actingAsStaff($noPay)->post(route('hr.integrations.clients.store'), $this->clientForm($payroll))->assertSessionHasErrors('name');
        $this->actingAsStaff($gulfPay)->post(route('hr.integrations.clients.store'), $this->clientForm($payroll))->assertSessionHasErrors('name');
        $this->assertSame(0, HrApiClient::query()->count());

        $this->actingAsStaff($noPay)->post(route('hr.integrations.clients.store'), $this->clientForm())->assertOk();
        $this->actingAsStaff($gulfPay)->post(route('hr.integrations.clients.store'), $this->clientForm($payroll + ['data_level' => HrAccessGrant::COMPANY, 'data_company_id' => $this->gulf->id]))->assertOk();
        $this->actingAsStaff($this->groupHr)->post(route('hr.integrations.clients.store'), $this->clientForm($payroll))->assertOk();
        $this->assertSame(3, HrApiClient::query()->count());

        $client = HrApiClient::query()->where('data_level', HrAccessGrant::GROUP)->whereJsonContains('scopes', ApiClients::READ_PAYROLL_INPUTS)->sole();
        $this->actingAsStaff($noPay)->post(route('hr.integrations.clients.rotate', $client))->assertSessionHasErrors('name');
    }

    public function test_webhook_addresses_must_be_https_on_the_public_internet(): void
    {
        foreach ([
            'http://hooks.example.com/hr',
            'https://localhost/hr',
            'https://127.0.0.1/hr',
            'https://169.254.169.254/latest/meta-data',
            'https://[::1]/hr',
            'https://[fd00::1]/hr',
            'https://[::ffff:10.0.0.1]/hr',
            'https://100.64.0.1/hr',
            'https://user:pass@hooks.example.com/hr',
            'https://inside.example.com/hr',
            'https://mixed.example.com/hr',
            'https://nowhere.example.com/hr',
            'https://hooks.example.com:22/hr',
            'ftp://hooks.example.com/hr',
        ] as $url) {
            $this->actingAsStaff($this->groupHr)->post(route('hr.integrations.endpoints.store'), $this->endpointForm(['url' => $url]))->assertSessionHasErrors('url');
        }

        $this->assertSame(0, HrWebhookEndpoint::query()->count());

        $response = $this->actingAsStaff($this->groupHr)->post(route('hr.integrations.endpoints.store'), $this->endpointForm())->assertOk();
        preg_match('/whsec_[A-Za-z0-9]{40}/', (string) $response->getContent(), $match);
        $endpoint = HrWebhookEndpoint::query()->sole();
        $this->assertSame($match[0], $endpoint->secret);
        $this->assertNotSame($match[0], $endpoint->getRawOriginal('secret'));
        $this->assertStringNotContainsString($match[0], (string) json_encode(AuditLog::query()->get()->toArray()));
        $this->assertTrue(AuditLog::query()->where('action', 'hr_webhook_endpoint_created')->exists());
    }

    public function test_the_door_scanner_token_is_issued_and_posts_attendance(): void
    {
        $response = $this->actingAsStaff($this->groupHr)->post(route('hr.integrations.scanner-tokens.store'), ['name' => 'Door scanner bot', 'days' => 90])->assertOk();
        preg_match('/<code class="hr-secret-value">([A-Za-z0-9]{64})<\/code>/', (string) $response->getContent(), $match);
        $this->assertNotEmpty($match);
        $token = MachineApiToken::query()->sole();
        $this->assertSame([MachineTokens::ABILITY_ATTENDANCE_IMPORT], $token->abilities);

        $file = UploadedFile::fake()->createWithContent('daily.csv', "User ID,Name,Department,Date,In,Out,Regular Hours,Overtime Hours,Total Work Hours\n");
        $this->post(route('api.hr.attendance-imports.store'), ['file' => $file], ['Authorization' => 'Bearer '.$match[1], 'Accept' => 'application/json'])->assertOk();

        $this->actingAsStaff($this->groupHr)->get(route('hr.integrations.index'))->assertOk()->assertSee('Door scanner bot');
        $this->actingAsStaff($this->groupHr)->post(route('hr.integrations.scanner-tokens.revoke', $token))->assertRedirect();
        $this->assertNotNull($token->fresh()->revoked_at);

        $wider = app(MachineTokens::class)->issue('Wider bot', 30, [MachineTokens::ABILITY_ATTENDANCE_IMPORT], $this->groupHr);
        $wider['token']->forceFill(['abilities' => [MachineTokens::ABILITY_ATTENDANCE_IMPORT, 'another_scope']])->save();
        $this->actingAsStaff($this->groupHr)->post(route('hr.integrations.scanner-tokens.revoke', $wider['token']))->assertNotFound();
    }

    public function test_csrf_guards_the_page_but_not_the_api(): void
    {
        $enforcing = fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        };
        foreach ([PreventRequestForgery::class, ValidateCsrfToken::class, VerifyCsrfToken::class] as $middleware) {
            $this->app->bind($middleware, $enforcing);
        }

        $this->actingAsStaff($this->groupHr)->post(route('hr.integrations.clients.store'), $this->clientForm())->assertStatus(419);
        $this->actingAsStaff($this->groupHr)->post(route('hr.integrations.endpoints.store'), $this->endpointForm())->assertStatus(419);
        $this->assertSame(0, HrApiClient::query()->count());

        $plain = app(ApiClients::class)->create('SAMPLE clock', [ApiClients::WRITE_ATTENDANCE], ['level' => 'group'], null, $this->groupHr)['plain'];
        $this->postJson(route('api.hr.v1.attendance-punches'), ['punches' => [['external_id' => 'x', 'person_id' => 999, 'at' => now()->toIso8601String(), 'direction' => 'in']]], ['Authorization' => 'Bearer '.$plain])
            ->assertOk()->assertJsonPath('data.rejected.0.reason', 'No such person.');
        $this->postJson(route('api.hr.v1.attendance-punches'), [])->assertUnauthorized();
    }

    public function test_switching_an_endpoint_off_and_removing_it_are_audited(): void
    {
        $endpoint = HrWebhookEndpoint::factory()->create(['events' => [WebhookEvents::LEAVE_APPROVED]]);

        $this->actingAsStaff($this->groupHr)->put(route('hr.integrations.endpoints.toggle', $endpoint), ['active' => 0])->assertRedirect();
        $this->assertFalse($endpoint->fresh()->is_active);
        $this->actingAsStaff($this->groupHr)->post(route('hr.integrations.endpoints.rotate', $endpoint))->assertOk()->assertSee('whsec_');
        $this->actingAsStaff($this->groupHr)->delete(route('hr.integrations.endpoints.destroy', $endpoint))->assertRedirect();
        $this->assertNull($endpoint->fresh());

        $this->assertSame(
            ['hr_webhook_endpoint_disabled', 'hr_webhook_endpoint_secret_rotated', 'hr_webhook_endpoint_removed'],
            AuditLog::query()->where('entity_type', 'hr_webhook_endpoint')->orderBy('id')->pluck('action')->all(),
        );
    }

    /**
     * @param  array<string, mixed>  $with
     * @return array<string, mixed>
     */
    private function clientForm(array $with = []): array
    {
        return $with + ['name' => 'SAMPLE payroll', 'scopes' => [ApiClients::READ_PEOPLE, ApiClients::READ_LEAVE], 'data_level' => HrAccessGrant::GROUP];
    }

    /**
     * @param  array<string, mixed>  $with
     * @return array<string, mixed>
     */
    private function endpointForm(array $with = []): array
    {
        return $with + ['name' => 'SAMPLE ERP', 'url' => 'https://hooks.example.com/hr', 'events' => [WebhookEvents::LEAVE_APPROVED], 'data_level' => HrAccessGrant::GROUP];
    }
}
