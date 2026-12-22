<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Demo\HrmsDemo;
use App\Hr\Integrations\HostResolver;
use App\Hr\Links\LinkCallFailed;
use App\Hr\Links\LinkClient;
use App\Hr\Links\Links;
use App\Hr\Links\LinkSigner;
use App\Hr\Links\LinkUrls;
use App\Models\AuditLog;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrLink;
use App\Models\HrLinkInvitation;
use App\Models\HrLinkPerson;
use App\Models\HrLinkSyncLog;
use App\Models\User;
use App\Notifications\HrNotice;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use ReflectionProperty;
use Tests\Feature\Hr\Concerns\LinksTwoInstalls;
use Tests\TestCase;

/**
 * Linking installs: pairing with a one-time invitation, the signed transport between them (signature, time window,
 * replays, strict payloads), who may open the Linked installs page, pausing, rotating, and ending with the head office
 * keeping or erasing what it received. Both installs live in one database; see LinksTwoInstalls.
 */
class LinkedInstallsTest extends TestCase
{
    use LazilyRefreshDatabase;
    use LinksTwoInstalls;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTwoInstalls();
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(HrmsDemo::class, 'active'))->setValue(null, false);
        parent::tearDown();
    }

    public function test_pairing_connects_both_sides_without_the_secret_ever_showing(): void
    {
        [$hoLink, $subLink] = $this->pair();

        $this->assertSame(HrLink::HEAD_OFFICE, $hoLink->side);
        $this->assertSame(HrLink::SUBSIDIARY, $subLink->side);
        $this->assertSame(HrLink::CONNECTED, $hoLink->status);
        $this->assertSame('SAMPLE Subsidiary', $hoLink->remote_name);
        $this->assertSame('SAMPLE Head Office', $subLink->remote_name);
        $this->assertSame(self::HO_URL, $subLink->remote_url);
        $this->assertSame($hoLink->secret, $subLink->fresh()->secret);
        $this->assertSame(64, strlen($hoLink->secret));
        $this->assertNotNull(HrLinkInvitation::query()->sole()->used_at);

        $secret = $hoLink->secret;
        $this->assertStringNotContainsString($secret, (string) json_encode(AuditLog::query()->get()->toArray()));
        $this->assertStringNotContainsString($secret, (string) \DB::table('hr_links')->where('id', $hoLink->id)->value('secret'));
        $this->assertTrue(AuditLog::query()->where('action', 'hr_link_connected')->count() === 2);

        $page = $this->actingAsStaff($this->hoAdmin)->get(route('hr.links.show', $hoLink))->assertOk();
        $page->assertSee('SAMPLE Subsidiary')->assertDontSee($secret);
        $this->actingAsStaff($this->hoAdmin)->get(route('hr.links.index'))->assertOk()->assertDontSee($secret);
    }

    public function test_an_invitation_is_shown_once_and_never_kept(): void
    {
        $response = $this->as('ho', fn () => $this->actingAsStaff($this->hoAdmin)->post(route('hr.links.invite')));
        $response->assertOk()->assertSee(Links::INVITATION_START);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        preg_match('/hrlink1\.[A-Za-z0-9_-]+/', $response->getContent(), $found);
        $offer = Links::readInvitation($found[0]);

        $this->assertSame(self::HO_URL, $offer['url']);
        $this->assertSame(hash('sha256', $offer['token']), HrLinkInvitation::query()->sole()->token_hash);
        $this->assertStringNotContainsString($offer['token'], (string) json_encode(AuditLog::query()->get()->toArray()));
        $this->actingAsStaff($this->hoAdmin)->get(route('hr.links.index'))->assertOk()->assertDontSee($found[0]);
    }

    public function test_an_invitation_works_once_and_not_after_72_hours(): void
    {
        $code = $this->as('ho', fn (): string => app(Links::class)->invite($this->hoAdmin));
        $offer = Links::readInvitation($code);
        $pairing = fn (string $installId): TestResponse => $this->as('ho', fn () => $this->postJson('/api/hr/link/v1/pair', [
            'token' => $offer['token'], 'install_id' => $installId, 'name' => 'Other', 'url' => 'https://other.example.test', 'half' => str_repeat('a', 64),
        ]));

        $pairing(str_repeat('a', 32))->assertOk()->assertJsonStructure(['link_key', 'install_id', 'name', 'half']);
        $pairing(str_repeat('b', 32))->assertStatus(403)->assertJsonPath('error.message', Links::INVITATION_REFUSED);

        $late = $this->as('ho', fn (): string => app(Links::class)->invite($this->hoAdmin));
        $this->travel(Links::INVITATION_HOURS + 1)->hours();
        $this->as('ho', fn () => $this->postJson('/api/hr/link/v1/pair', [
            'token' => Links::readInvitation($late)['token'], 'install_id' => str_repeat('c', 32), 'name' => 'Late', 'url' => 'https://late.example.test', 'half' => str_repeat('a', 64),
        ]))->assertStatus(403);
        $this->assertSame(1, HrLink::query()->count());
    }

    public function test_an_install_cannot_link_to_itself(): void
    {
        $code = $this->as('ho', fn (): string => app(Links::class)->invite($this->hoAdmin));

        try {
            $this->as('ho', fn () => app(Links::class)->connect($code, $this->hoAdmin));
            $this->fail('A self-link was accepted.');
        } catch (InvalidArgumentException $refused) {
            $this->assertStringContainsString('cannot be linked to itself', $refused->getMessage());
        }

        $this->as('ho', fn () => $this->postJson('/api/hr/link/v1/pair', [
            'token' => Links::readInvitation($code)['token'], 'install_id' => str_repeat('h', 32), 'name' => 'Me', 'url' => 'https://elsewhere.example.test', 'half' => str_repeat('a', 64),
        ]))->assertStatus(403);
        $this->assertSame(0, HrLink::query()->count());
        Http::assertNothingSent();
    }

    public function test_a_subsidiary_reports_to_one_head_office_at_most(): void
    {
        $this->pair();
        $second = Links::INVITATION_START.rtrim(strtr(base64_encode((string) json_encode(['u' => 'https://second.example.test', 't' => str_repeat('T', 48), 'i' => str_repeat('k', 32), 'n' => 'Second head office'])), '+/', '-_'), '=');

        $this->expectException(InvalidArgumentException::class);
        $this->as('sub', fn () => app(Links::class)->connect($second, $this->subAdmin));
    }

    public function test_private_and_plain_http_addresses_are_refused_unless_switched_on_outside_production(): void
    {
        $refusesEvery = function (): void {
            foreach (['http://hooks.example.com', 'https://10.0.0.5', 'https://127.0.0.1', 'https://169.254.169.254', 'https://user:pass@hooks.example.com'] as $address) {
                try {
                    app(LinkUrls::class)->check($address);
                    $this->fail($address.' was accepted.');
                } catch (InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
        };

        $this->assertTrue(LinkUrls::allowsLocal());
        $this->assertSame('127.0.0.1', app(LinkUrls::class)->check('http://127.0.0.1:8001')['host']);

        config(['hr.links.allow_local' => false]);
        $this->assertFalse(LinkUrls::allowsLocal(), 'A non-production environment alone does not allow local addresses.');
        $refusesEvery();

        config(['hr.links.allow_local' => true]);
        $this->app['env'] = 'production';

        try {
            $this->assertFalse(LinkUrls::allowsLocal(), 'The switch is ignored in production.');
            $refusesEvery();
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_pairing_checks_the_invitation_before_anything_else_and_refuses_alike(): void
    {
        $lookups = new class extends HostResolver
        {
            /** @var list<string> */
            public array $hosts = [];

            public function resolve(string $host): array
            {
                $this->hosts[] = $host;

                return [];
            }
        };
        $this->app->instance(HostResolver::class, $lookups);
        $this->pair();
        $lookups->hosts = [];
        $pairing = fn (array $offer): TestResponse => $this->as('ho', fn () => $this->postJson('/api/hr/link/v1/pair', $offer + [
            'token' => str_repeat('Q', 48), 'install_id' => str_repeat('n', 32), 'name' => 'Other', 'url' => 'https://other.example.test', 'half' => str_repeat('a', 64),
        ]));

        // The first pairing call plus these nine refusals use up the ten a minute: failures count against the limit.
        foreach ([
            ['url' => 'https://10.0.0.5'],
            ['url' => 'https://internal.example.test'],
            ['install_id' => str_repeat('s', 32)],
            ['install_id' => str_repeat('h', 32)],
            ['token' => 'short'],
            ['url' => str_repeat('x', 900)],
        ] as $offer) {
            $pairing($offer)->assertStatus(403)->assertJsonPath('error.message', Links::INVITATION_REFUSED);
        }

        foreach (['not json', '[1, 2]', (string) json_encode(['token' => str_repeat('Q', 48), 'name' => str_repeat('x', 5000)])] as $body) {
            $this->as('ho', fn () => $this->call('POST', '/api/hr/link/v1/pair', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body))
                ->assertStatus(403)->assertJsonPath('error.message', Links::INVITATION_REFUSED);
        }

        $this->assertSame([], $lookups->hosts, 'No address is looked up before the invitation is known to be open.');
        $pairing([])->assertStatus(429);
        $this->travel(61)->seconds();

        HrLink::query()->where('side', HrLink::SUBSIDIARY)->update(['status' => HrLink::ENDED]);
        $code = $this->as('ho', fn (): string => app(Links::class)->invite($this->hoAdmin));
        $pairing(['token' => Links::readInvitation($code)['token'], 'install_id' => str_repeat('s', 32)])
            ->assertStatus(403)->assertJsonPath('error.message', 'That install is already linked to this one.');
        $this->assertNull(HrLinkInvitation::query()->latest('id')->first()->used_at, 'A refused pairing does not use the invitation up.');
        $this->assertSame(['other.example.test'], $lookups->hosts);
    }

    public function test_only_group_hr_and_administrators_open_linked_installs(): void
    {
        $company = HrCompany::factory()->create();
        $companyHr = User::factory()->role(Role::HumanResources)->create();
        HrAccessGrant::factory()->holder($companyHr)->company($company)->create();
        $employee = User::factory()->role(Role::Employee)->create();
        $groupHr = User::factory()->role(Role::HumanResources)->create();

        $this->actingAsStaff($companyHr)->get(route('hr.links.index'))->assertForbidden();
        $this->actingAsStaff($employee)->get(route('hr.links.index'))->assertForbidden();
        $this->actingAsStaff($companyHr)->post(route('hr.links.invite'))->assertForbidden();
        $this->actingAsStaff($groupHr)->get(route('hr.links.index'))->assertOk()->assertSee('Linked installs');
        $this->actingAsStaff($this->hoAdmin)->get(route('hr.links.index'))->assertOk();
    }

    public function test_a_call_with_a_wrong_signature_is_refused_with_the_same_answer(): void
    {
        [$hoLink] = $this->pair();

        $this->signed($hoLink, 'sync', $this->emptySync(), secret: str_repeat('0', 64))
            ->assertStatus(401)->assertJsonPath('error.message', 'The call could not be verified.');
        $this->signed($hoLink, 'sync', $this->emptySync(), key: str_repeat('z', 40))
            ->assertStatus(401)->assertJsonPath('error.message', 'The call could not be verified.');
        $this->postJson('/api/hr/link/v1/sync', $this->emptySync())->assertStatus(401);
    }

    public function test_a_call_signed_for_one_endpoint_or_method_is_refused_at_another(): void
    {
        [$hoLink] = $this->pair();

        $this->signed($hoLink, 'sync', $this->emptySync(), signedFor: 'notice')
            ->assertStatus(401)->assertJsonPath('error.message', 'The call could not be verified.');
        $this->signed($hoLink, 'transfer', $this->emptySync(), signedFor: 'sync')->assertStatus(401);
        $this->signed($hoLink, 'sync', $this->emptySync(), method: 'PUT')->assertStatus(401);
        $this->signed($hoLink, 'sync', $this->emptySync())->assertOk();

        $this->assertNotSame(
            LinkSigner::signature($hoLink->secret, 'POST', '/api/hr/link/v1/sync', 1, 'r', 'k', HrLink::HEAD_OFFICE, '{}'),
            LinkSigner::signature($hoLink->secret, 'GET', '/api/hr/link/v1/sync', 1, 'r', 'k', HrLink::HEAD_OFFICE, '{}'),
        );
    }

    public function test_a_stale_call_and_a_replayed_call_are_refused(): void
    {
        [$hoLink] = $this->pair();

        $this->signed($hoLink, 'sync', $this->emptySync(), time: now()->getTimestamp() - LinkSigner::TOLERANCE_SECONDS - 5)->assertStatus(401);
        $this->signed($hoLink, 'sync', $this->emptySync(), time: now()->getTimestamp() + LinkSigner::TOLERANCE_SECONDS + 5)->assertStatus(401);

        $requestId = bin2hex(random_bytes(16));
        $this->signed($hoLink, 'sync', $this->emptySync(), requestId: $requestId)->assertOk();
        $this->signed($hoLink, 'sync', $this->emptySync(), requestId: $requestId)->assertStatus(401);
    }

    public function test_payloads_are_validated_strictly_and_capped(): void
    {
        [$hoLink, $subLink] = $this->pair();
        $sharing = ['org' => true, 'directory' => true, 'leave' => false, 'pay' => false];
        $person = fn (int $i): array => ['id' => 'p'.$i, 'name' => 'Person '.$i, 'work_email' => null, 'job_title' => null, 'company_id' => null, 'branch_id' => null, 'department_id' => null, 'grade' => null, 'manager_id' => null, 'joined_on' => null, 'left_on' => null, 'status' => 'active'];

        $this->signed($hoLink, 'sync', ['dataset' => 'directory', 'mode' => 'changes', 'run' => null, 'final' => false, 'sharing' => $sharing, 'records' => array_map($person, range(1, 501))])->assertStatus(422);
        $this->signed($hoLink, 'sync', ['dataset' => 'salaries', 'mode' => 'changes', 'run' => null, 'final' => false, 'sharing' => $sharing, 'records' => []])->assertStatus(422);
        $this->signed($hoLink, 'sync', ['dataset' => 'directory', 'mode' => 'changes', 'run' => null, 'final' => false, 'sharing' => $sharing + ['extra' => true], 'records' => []])->assertStatus(422);
        $this->signed($hoLink, 'sync', ['dataset' => 'directory', 'mode' => 'changes', 'run' => null, 'final' => false, 'sharing' => $sharing, 'records' => [$person(1) + ['salary' => 9000]]])->assertStatus(422);
        $this->signed($hoLink, 'sync', ['dataset' => 'directory', 'mode' => 'changes', 'run' => null, 'final' => false, 'sharing' => $sharing, 'records' => [array_merge($person(1), ['name' => str_repeat('x', 300)])]])->assertStatus(422);
        $this->signed($hoLink, 'sync', ['dataset' => 'leave', 'mode' => 'changes', 'run' => null, 'final' => false, 'sharing' => $sharing, 'records' => [['id' => 'l1']]])
            ->assertStatus(422)->assertJsonPath('error.message', 'This dataset is not shared on this link.');
        $this->signed($hoLink, 'sync', ['dataset' => 'directory', 'mode' => 'changes', 'run' => null, 'final' => false, 'sharing' => $sharing, 'records' => [$person(1)]])->assertOk();
        $this->signed($hoLink, 'sync', 'not json')->assertStatus(400);
        $this->signed($hoLink, 'sync', ['records' => str_repeat('x', 1048600)])->assertStatus(400);

        $this->assertSame(['p1'], HrLinkPerson::query()->pluck('external_id')->all());
        $this->assertSame($subLink->link_key, $hoLink->link_key);
    }

    public function test_pausing_stops_the_sync_until_the_same_side_resumes(): void
    {
        [$hoLink, $subLink] = $this->pair();

        $this->as('sub', fn () => app(Links::class)->pause($subLink, $this->subAdmin));
        $this->deliverOutbox();

        $this->assertSame(HrLink::PAUSED, $hoLink->fresh()->status);
        $this->assertSame(HrLink::PAUSED_THERE, $hoLink->fresh()->paused_by);
        $this->signed($hoLink->fresh(), 'sync', $this->emptySync())->assertStatus(409);
        $this->actingAsStaff($this->hoAdmin)->post(route('hr.links.resume', $hoLink))->assertSessionHasErrors('link');

        $this->as('sub', fn () => app(Links::class)->resume($subLink->fresh(), $this->subAdmin));
        $this->deliverOutbox();
        $this->assertSame(HrLink::CONNECTED, $hoLink->fresh()->status);
    }

    public function test_the_head_office_replaces_the_secret_and_the_old_one_works_for_an_hour(): void
    {
        [$hoLink, $subLink] = $this->pair();
        $old = $hoLink->secret;
        Notification::fake();

        $this->as('ho', fn () => app(Links::class)->rotate($hoLink, $this->hoAdmin));

        $this->assertTrue(AuditLog::query()->where('action', 'hr_link_secret_rotated_there')->where('entity_id', (string) $subLink->id)->exists());
        Notification::assertSentTo($this->subAdmin, HrNotice::class, fn (HrNotice $notice): bool => $notice->kind === HrNotice::LINK_SECRET_ROTATED
            && str_contains($notice->body, 'pair again') && $notice->url === route('hr.links.show', $subLink));

        $this->assertNotSame($old, $hoLink->fresh()->secret);
        $this->assertSame($hoLink->fresh()->secret, $subLink->fresh()->secret);
        $this->signed($hoLink->fresh(), 'sync', $this->emptySync(), secret: $old)->assertOk();
        $this->travel(Links::PREVIOUS_SECRET_MINUTES + 1)->minutes();
        $this->signed($hoLink->fresh(), 'sync', $this->emptySync(), secret: $old)->assertStatus(401);
        $this->signed($hoLink->fresh(), 'sync', $this->emptySync())->assertOk();
        $this->assertStringNotContainsString($hoLink->fresh()->secret, (string) json_encode(AuditLog::query()->get()->toArray()));
    }

    public function test_a_rotation_is_taken_only_under_the_current_secret(): void
    {
        [$hoLink, $subLink] = $this->pair();
        $old = $subLink->secret;
        $this->as('ho', fn () => app(Links::class)->rotate($hoLink, $this->hoAdmin));
        $current = $subLink->fresh()->secret;

        $this->signedToSubsidiary($subLink->fresh(), 'notice', ['event' => 'rotate', 'half' => str_repeat('b', 64)], $old)->assertStatus(403);
        $this->assertSame($current, $subLink->fresh()->secret, 'The secret kept after a rotation cannot start another.');

        $this->signedToSubsidiary($subLink->fresh(), 'notice', ['event' => 'paused'], $old)->assertOk();
        $this->signedToSubsidiary($subLink->fresh(), 'notice', ['event' => 'rotate', 'half' => str_repeat('b', 64)], $current)->assertOk();
        $this->assertSame(LinkSigner::rotated($current, str_repeat('b', 64)), $subLink->fresh()->secret);
    }

    public function test_ending_with_keep_freezes_the_data_and_marks_it_no_longer_linked(): void
    {
        [$hoLink, $subLink] = $this->pair();
        $this->receivePerson($hoLink);

        $this->actingAsStaff($this->hoAdmin)->post(route('hr.links.end', $hoLink), ['keep' => 'keep'])->assertRedirect();
        $this->deliverOutbox();

        $this->assertSame(HrLink::ENDED, $hoLink->fresh()->status);
        $this->assertSame(HrLink::ENDED, $subLink->fresh()->status);
        $this->assertTrue($hoLink->fresh()->data_kept);
        $this->assertSame(1, HrLinkPerson::query()->where('link_id', $hoLink->id)->count());
        $this->signed($hoLink->fresh(), 'sync', $this->emptySync())->assertStatus(409);
        $this->actingAsStaff($this->hoAdmin)->get(route('hr.links.index'))->assertSee('No longer linked');
    }

    public function test_ending_with_erase_removes_every_row_received_and_is_audited(): void
    {
        [$hoLink] = $this->pair();
        $this->receivePerson($hoLink);

        $this->actingAsStaff($this->hoAdmin)->post(route('hr.links.end', $hoLink), ['keep' => 'erase'])->assertRedirect();

        foreach (['hr_link_org_units', 'hr_link_people', 'hr_link_figures', 'hr_link_leave', 'hr_link_leave_balances', 'hr_link_attendance', 'hr_link_pay'] as $table) {
            $this->assertSame(0, \DB::table($table)->where('link_id', $hoLink->id)->count(), $table);
        }

        $this->assertFalse($hoLink->fresh()->data_kept);
        $this->assertTrue(AuditLog::query()->where('action', 'hr_link_data_erased')->exists());
    }

    public function test_a_subsidiary_can_ask_the_head_office_to_erase_its_data(): void
    {
        [$hoLink, $subLink] = $this->pair();
        $this->receivePerson($hoLink);

        $this->as('sub', fn () => app(Links::class)->end($subLink, false, $this->subAdmin));
        $this->as('sub', fn () => app(Links::class)->askToErase($subLink->fresh(), $this->subAdmin));
        $this->deliverOutbox();

        $this->assertSame(HrLink::ENDED, $hoLink->fresh()->status);
        $this->assertSame(0, HrLinkPerson::query()->where('link_id', $hoLink->id)->count());
        $this->assertFalse($hoLink->fresh()->data_kept);
    }

    public function test_nothing_is_sent_or_taken_in_the_demo(): void
    {
        [$hoLink, $subLink] = $this->pair();
        (new ReflectionProperty(HrmsDemo::class, 'active'))->setValue(null, true);
        Http::fake();

        $this->assertContains($this->signed($hoLink, 'sync', $this->emptySync())->getStatusCode(), [404, 503]);
        $this->assertContains($this->postJson('/api/hr/link/v1/pair', ['token' => str_repeat('a', 48)])->getStatusCode(), [404, 503]);
        $this->assertSame(0, HrLinkSyncLog::query()->count());

        try {
            app(LinkClient::class)->call($subLink, 'sync', $this->emptySync());
            $this->fail('A call was made from the demo.');
        } catch (LinkCallFailed) {
            $this->addToAssertionCount(1);
        }

        $this->artisan('hr:links-sync')->assertSuccessful();
        Http::assertNothingSent();
    }

    /** @return array<string, mixed> */
    private function emptySync(): array
    {
        return ['dataset' => 'organisation', 'mode' => 'changes', 'run' => null, 'final' => false, 'sharing' => ['org' => false, 'directory' => false, 'leave' => false, 'pay' => false], 'records' => []];
    }

    private function receivePerson(HrLink $hoLink): void
    {
        $this->signed($hoLink, 'sync', ['dataset' => 'directory', 'mode' => 'changes', 'run' => null, 'final' => false, 'sharing' => ['org' => false, 'directory' => true, 'leave' => false, 'pay' => false], 'records' => [
            ['id' => '7', 'name' => 'SAMPLE Person', 'work_email' => 'person@example.com', 'job_title' => 'Clerk', 'company_id' => null, 'branch_id' => null, 'department_id' => null, 'grade' => null, 'manager_id' => null, 'joined_on' => '2024-01-01', 'left_on' => null, 'status' => 'active'],
        ]])->assertOk();
    }

    /**
     * A call to the head office's half of a link, signed the way the subsidiary's code signs it. $signedFor and $method
     * sign it for another endpoint or method than the one it is sent to.
     *
     * @param  array<string, mixed>|string  $data
     */
    private function signed(HrLink $hoLink, string $endpoint, array|string $data, ?string $secret = null, ?int $time = null, ?string $requestId = null, ?string $key = null, ?string $signedFor = null, string $method = 'POST'): TestResponse
    {
        $body = is_string($data) ? $data : LinkClient::encode($data);
        $headers = LinkSigner::headers($secret ?? $hoLink->secret, $key ?? $hoLink->link_key, HrLink::HEAD_OFFICE, $method, LinkClient::PATH.($signedFor ?? $endpoint), $body, $time ?? now()->getTimestamp(), $requestId);

        return $this->as('ho', fn () => $this->call('POST', LinkClient::PATH.$endpoint, [], [], [], $this->signedServer($headers), $body));
    }

    /**
     * A call to the subsidiary's half of a link, signed the way the head office's code signs it.
     *
     * @param  array<string, mixed>  $data
     */
    private function signedToSubsidiary(HrLink $subLink, string $endpoint, array $data, string $secret): TestResponse
    {
        $body = LinkClient::encode($data);
        $headers = LinkSigner::headers($secret, $subLink->link_key, HrLink::SUBSIDIARY, 'POST', LinkClient::PATH.$endpoint, $body, now()->getTimestamp());

        return $this->as('sub', fn () => $this->call('POST', LinkClient::PATH.$endpoint, [], [], [], $this->signedServer($headers), $body));
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private function signedServer(array $headers): array
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $server;
    }
}
