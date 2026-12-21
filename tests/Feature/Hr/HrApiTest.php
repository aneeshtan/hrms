<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Integrations\ApiClients;
use App\Models\AuditLog;
use App\Models\EmployeeMovement;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrApiClient;
use App\Models\HrApiPunch;
use App\Models\HrAttendanceDay;
use App\Models\HrCompany;
use App\Models\HrPayrollRun;
use App\Models\HrPayrollRunLine;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The HR API (routes/hr-api.php): a hashed Bearer token names the client, each route needs its permission, and a client
 * limited to one company never reads another company's people, leave, attendance, movements or payroll. Pay never
 * leaves through the people endpoints.
 */
class HrApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $oman;

    private User $admin;

    private User $inGulf;

    private User $inOman;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-03-10 06:00:00', 'UTC'));
        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE', 'timezone' => 'Asia/Dubai']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);
        $this->admin = User::factory()->role(Role::Administrator)->create();
        $this->inGulf = $this->staffIn($this->gulf, 'Gina Gulf', 'AE-0001');
        $this->inOman = $this->staffIn($this->oman, 'Omar Oman', 'OM-0001');
    }

    public function test_no_token_a_wrong_one_an_expired_one_and_a_revoked_one_get_the_same_401(): void
    {
        $url = route('api.hr.v1.people.index');
        $this->getJson($url)->assertUnauthorized()->assertJsonPath('error.code', 'unauthorized')->assertHeader('WWW-Authenticate', 'Bearer');
        $this->getJson($url, ['Authorization' => 'Bearer hrk_'.str_repeat('x', 48)])->assertUnauthorized();
        $this->getJson($url, ['Authorization' => 'Basic abc'])->assertUnauthorized();

        $expiring = $this->issue([ApiClients::READ_PEOPLE], days: 1);
        $this->api($expiring['plain'], $url)->assertOk();
        $this->travel(2)->days();
        $this->api($expiring['plain'], $url)->assertUnauthorized();

        $revoked = $this->issue([ApiClients::READ_PEOPLE]);
        app(ApiClients::class)->revoke($revoked['client'], $this->admin);
        $this->api($revoked['plain'], $url)->assertUnauthorized()->assertExactJson(['error' => ['code' => 'unauthorized', 'message' => 'A valid API token is required.']]);
    }

    public function test_a_rotated_token_stops_working_and_the_new_one_works(): void
    {
        $issued = $this->issue([ApiClients::READ_PEOPLE]);
        $fresh = app(ApiClients::class)->rotate($issued['client'], $this->admin);

        $this->api($issued['plain'], route('api.hr.v1.people.index'))->assertUnauthorized();
        $this->api($fresh, route('api.hr.v1.people.index'))->assertOk();
    }

    public function test_the_token_is_kept_only_as_a_hash_and_use_is_recorded(): void
    {
        $issued = $this->issue([ApiClients::READ_PEOPLE]);
        $client = $issued['client']->fresh();

        $this->assertSame(hash('sha256', $issued['plain']), $client->token_hash);
        $this->assertStringNotContainsString($issued['plain'], (string) json_encode($client->getAttributes()));
        $this->assertStringNotContainsString($issued['plain'], (string) json_encode(AuditLog::query()->get()->toArray()));

        $this->api($issued['plain'], route('api.hr.v1.people.index'), ['REMOTE_ADDR' => '203.0.113.9'])->assertOk();
        $client->refresh();
        $this->assertNotNull($client->last_used_at);
        $this->assertNotNull($client->last_used_ip);
    }

    public function test_a_token_in_the_address_is_refused(): void
    {
        $issued = $this->issue([ApiClients::READ_PEOPLE]);

        $this->getJson(route('api.hr.v1.people.index', ['access_token' => $issued['plain']]))
            ->assertStatus(400)->assertJsonPath('error.code', 'bad_request');
        $this->api($issued['plain'], route('api.hr.v1.people.index', ['token' => 'x']))->assertStatus(400);
    }

    public function test_each_route_needs_its_permission(): void
    {
        $plain = $this->issue([ApiClients::READ_ORGANISATION])['plain'];

        $this->api($plain, route('api.hr.v1.organisation'))->assertOk();
        foreach ([
            route('api.hr.v1.people.index'),
            route('api.hr.v1.people.show', $this->inGulf),
            route('api.hr.v1.leave-requests'),
            route('api.hr.v1.leave-balances'),
            route('api.hr.v1.attendance-days', ['from' => '2027-03-01', 'to' => '2027-03-09']),
            route('api.hr.v1.movements', ['from' => '2027-01-01', 'to' => '2027-03-09']),
            route('api.hr.v1.payroll-runs'),
            route('api.hr.v1.payroll-inputs', 1),
        ] as $url) {
            $this->api($plain, $url)->assertForbidden()->assertJsonPath('error.code', 'forbidden');
        }

        $this->api($plain, route('api.hr.v1.attendance-punches'), method: 'POST', body: ['punches' => []])->assertForbidden();
    }

    public function test_people_never_carry_pay_or_private_details(): void
    {
        $plain = $this->issue([ApiClients::READ_PEOPLE])['plain'];

        $response = $this->api($plain, route('api.hr.v1.people.show', $this->inGulf))->assertOk()
            ->assertJsonPath('data.employee_no', 'AE-0001')
            ->assertJsonPath('data.company_id', $this->gulf->id)
            ->assertJsonPath('data.status', 'active');

        $body = (string) $response->getContent();
        foreach (['basic', 'housing', 'salary', 'bank', 'date_of_birth', 'nationality', 'personal_phone', '3000'] as $private) {
            $this->assertStringNotContainsString($private, $body);
        }
    }

    public function test_a_client_limited_to_one_company_reads_only_its_people(): void
    {
        $gulfOnly = $this->issue([ApiClients::READ_PEOPLE, ApiClients::READ_ORGANISATION], ['level' => HrAccessGrant::COMPANY, 'company_id' => $this->gulf->id])['plain'];
        $group = $this->issue([ApiClients::READ_PEOPLE])['plain'];

        $ids = collect($this->api($gulfOnly, route('api.hr.v1.people.index'))->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$this->inGulf->id], $ids);
        $this->api($gulfOnly, route('api.hr.v1.people.show', $this->inOman))->assertNotFound()->assertExactJson(['error' => ['code' => 'not_found', 'message' => 'Not found.']]);
        $this->api($gulfOnly, route('api.hr.v1.people.show', 999999))->assertNotFound()->assertExactJson(['error' => ['code' => 'not_found', 'message' => 'Not found.']]);

        $this->api($gulfOnly, route('api.hr.v1.organisation'))->assertOk()
            ->assertJsonPath('data.countries', ['AE'])
            ->assertJsonCount(1, 'data.companies');

        $groupIds = collect($this->api($group, route('api.hr.v1.people.index'))->json('data'))->pluck('id');
        $this->assertTrue($groupIds->contains($this->inOman->id));
        $this->assertTrue($groupIds->contains($this->admin->id));
    }

    public function test_a_country_limit_reaches_every_company_in_the_country(): void
    {
        $dubai = HrCompany::factory()->branchOf($this->gulf)->create(['name' => 'SAMPLE Gulf Dubai']);
        $inBranch = $this->staffIn($dubai, 'Bea Branch', 'AE-0002');
        $plain = $this->issue([ApiClients::READ_PEOPLE], ['level' => HrAccessGrant::COUNTRY, 'country' => 'AE'])['plain'];

        $ids = collect($this->api($plain, route('api.hr.v1.people.index'))->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertSame(collect([$this->inGulf->id, $inBranch->id])->sort()->values()->all(), $ids);
    }

    public function test_people_are_paged_and_filtered_by_updated_since(): void
    {
        $plain = $this->issue([ApiClients::READ_PEOPLE])['plain'];

        $this->api($plain, route('api.hr.v1.people.index', ['per_page' => 1, 'page' => 2]))->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.page', 2);
        $this->api($plain, route('api.hr.v1.people.index', ['per_page' => 5000]))->assertOk()->assertJsonPath('meta.per_page', 200);
        $this->api($plain, route('api.hr.v1.people.index', ['per_page' => 'lots']))->assertUnprocessable()->assertJsonPath('error.code', 'invalid');
        $this->api($plain, route('api.hr.v1.people.index', ['updated_since' => 'not a time']))->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['updated_since']]]);

        $this->travel(1)->hours();
        $since = now()->subMinute()->toIso8601ZuluString();
        $this->inOman->employeeProfile->update(['designation' => 'SAMPLE Lead']);

        $ids = collect($this->api($plain, route('api.hr.v1.people.index', ['updated_since' => $since]))->json('data'))->pluck('id')->all();
        $this->assertSame([$this->inOman->id], $ids);
    }

    public function test_leave_requests_and_balances_follow_the_limit_and_leave_out_the_reason(): void
    {
        LeaveRequest::factory()->approved()->create(['user_id' => $this->inGulf->id, 'reason' => 'SAMPLE private reason']);
        LeaveRequest::factory()->create(['user_id' => $this->inOman->id]);
        $plain = $this->issue([ApiClients::READ_LEAVE], ['level' => HrAccessGrant::COMPANY, 'company_id' => $this->gulf->id])['plain'];

        $response = $this->api($plain, route('api.hr.v1.leave-requests'))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.person_id', $this->inGulf->id)
            ->assertJsonPath('data.0.status', 'approved');
        $this->assertStringNotContainsString('SAMPLE private reason', (string) $response->getContent());
        $this->api($plain, route('api.hr.v1.leave-requests', ['status' => 'nonsense']))->assertUnprocessable();

        $balances = $this->api($plain, route('api.hr.v1.leave-balances', ['year' => 2027]))->assertOk()->json('data');
        $this->assertSame([$this->inGulf->id], array_column($balances, 'person_id'));
        $annual = collect($balances[0]['balances'])->firstWhere('type', 'annual');
        $this->assertSame(1.0, (float) $annual['taken']);
    }

    public function test_attendance_days_follow_the_limit_and_need_a_short_range(): void
    {
        HrAttendanceDay::factory()->create(['user_id' => $this->inGulf->id, 'scanner_user_id' => 'g1', 'work_date' => '2027-03-08']);
        HrAttendanceDay::factory()->create(['user_id' => $this->inOman->id, 'scanner_user_id' => 'o1', 'work_date' => '2027-03-08']);
        HrAttendanceDay::factory()->create(['user_id' => null, 'scanner_user_id' => 'nobody', 'work_date' => '2027-03-08']);
        $gulfOnly = $this->issue([ApiClients::READ_ATTENDANCE], ['level' => HrAccessGrant::COMPANY, 'company_id' => $this->gulf->id])['plain'];
        $group = $this->issue([ApiClients::READ_ATTENDANCE])['plain'];

        $this->api($gulfOnly, route('api.hr.v1.attendance-days', ['from' => '2027-03-01', 'to' => '2027-03-09']))->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.person_id', $this->inGulf->id);
        $this->api($group, route('api.hr.v1.attendance-days', ['from' => '2027-03-01', 'to' => '2027-03-09']))->assertOk()->assertJsonCount(2, 'data');
        $this->api($group, route('api.hr.v1.attendance-days'))->assertUnprocessable();
        $this->api($group, route('api.hr.v1.attendance-days', ['from' => '2026-01-01', 'to' => '2027-03-09']))->assertUnprocessable();
    }

    public function test_punches_fill_the_day_and_a_repeat_changes_nothing(): void
    {
        $plain = $this->issue([ApiClients::WRITE_ATTENDANCE])['plain'];
        $body = ['punches' => [
            ['external_id' => 'clock-1', 'employee_no' => 'AE-0001', 'at' => '2027-03-09T08:58:00+04:00', 'direction' => 'in'],
            ['external_id' => 'clock-2', 'person_id' => $this->inGulf->id, 'at' => '2027-03-09T13:30:00Z', 'direction' => 'out'],
        ]];

        $this->api($plain, route('api.hr.v1.attendance-punches'), method: 'POST', body: $body)->assertOk()
            ->assertExactJson(['data' => ['accepted' => 2, 'duplicates' => 0, 'rejected' => []]]);

        $day = HrAttendanceDay::query()->where('user_id', $this->inGulf->id)->sole();
        $this->assertSame('2027-03-09', $day->work_date->toDateString());
        $this->assertSame('08:58:00', $day->first_in);
        $this->assertSame('17:30:00', $day->last_out);
        $this->assertSame(512, $day->total_minutes);
        $this->assertSame('punch', $day->source);

        $this->api($plain, route('api.hr.v1.attendance-punches'), method: 'POST', body: $body)->assertOk()
            ->assertExactJson(['data' => ['accepted' => 0, 'duplicates' => 2, 'rejected' => []]]);
        $this->assertSame(2, HrApiPunch::query()->count());
        $this->assertSame(1, HrAttendanceDay::query()->count());
    }

    public function test_punches_for_people_outside_the_limit_are_refused_like_unknown_people(): void
    {
        $plain = $this->issue([ApiClients::WRITE_ATTENDANCE], ['level' => HrAccessGrant::COMPANY, 'company_id' => $this->gulf->id])['plain'];

        $this->api($plain, route('api.hr.v1.attendance-punches'), method: 'POST', body: ['punches' => [
            ['external_id' => 'a', 'employee_no' => 'OM-0001', 'at' => '2027-03-09T08:00:00Z', 'direction' => 'in'],
            ['external_id' => 'b', 'employee_no' => 'XX-9999', 'at' => '2027-03-09T08:00:00Z', 'direction' => 'in'],
            ['external_id' => 'c', 'employee_no' => 'AE-0001', 'at' => '2027-04-09T08:00:00Z', 'direction' => 'in'],
        ]])->assertOk()
            ->assertJsonPath('data.accepted', 0)
            ->assertJsonPath('data.rejected.0.reason', 'No such person.')
            ->assertJsonPath('data.rejected.1.reason', 'No such person.')
            ->assertJsonPath('data.rejected.2.external_id', 'c');
        $this->assertSame(0, HrAttendanceDay::query()->count());
    }

    public function test_punches_are_checked_strictly(): void
    {
        $plain = $this->issue([ApiClients::WRITE_ATTENDANCE])['plain'];
        $url = route('api.hr.v1.attendance-punches');

        $this->api($plain, $url, method: 'POST', body: [])->assertUnprocessable()->assertJsonPath('error.code', 'invalid');
        $this->api($plain, $url, method: 'POST', body: ['punches' => [['external_id' => 'x', 'employee_no' => 'AE-0001', 'at' => '9 March', 'direction' => 'in']]])->assertUnprocessable();
        $this->api($plain, $url, method: 'POST', body: ['punches' => [['external_id' => 'x', 'employee_no' => 'AE-0001', 'at' => '2027-03-09T08:00:00Z', 'direction' => 'sideways']]])->assertUnprocessable();
        $this->api($plain, $url, method: 'POST', body: ['punches' => [['external_id' => 'x', 'employee_no' => 'AE-0001', 'at' => '2027-03-09T08:00:00Z', 'direction' => 'in', 'user_id' => 1]]])->assertUnprocessable();
        $this->api($plain, $url, method: 'POST', body: ['punches' => array_fill(0, 501, ['external_id' => 'x', 'employee_no' => 'AE-0001', 'at' => '2027-03-09T08:00:00Z', 'direction' => 'in'])])->assertUnprocessable();
    }

    public function test_movements_list_joiners_leavers_and_transfers_within_the_limit_without_pay(): void
    {
        $this->inGulf->employeeProfile->update(['joined_on' => '2027-02-01']);
        $this->inOman->employeeProfile->update(['left_on' => '2027-02-20']);
        EmployeeMovement::factory()->applied(['company_id' => ['from' => $this->oman->id, 'to' => $this->gulf->id], 'designation' => ['from' => 'A', 'to' => 'B']], '2027-02-15')
            ->create(['user_id' => $this->inGulf->id, 'kind' => 'transfer', 'pay_change' => '{"basic":"9999"}']);
        $gulfOnly = $this->issue([ApiClients::READ_MOVEMENTS], ['level' => HrAccessGrant::COMPANY, 'company_id' => $this->gulf->id])['plain'];
        $omanOnly = $this->issue([ApiClients::READ_MOVEMENTS], ['level' => HrAccessGrant::COMPANY, 'company_id' => $this->oman->id])['plain'];

        $gulf = $this->api($gulfOnly, route('api.hr.v1.movements', ['from' => '2027-01-01', 'to' => '2027-03-09']))->assertOk();
        $this->assertSame(['joiner', 'transfer'], array_column($gulf->json('data'), 'type'));
        $this->assertSame($this->gulf->id, $gulf->json('data.1.changes.company_id.to'));
        $this->assertStringNotContainsString('9999', (string) $gulf->getContent());

        $oman = $this->api($omanOnly, route('api.hr.v1.movements', ['from' => '2027-01-01', 'to' => '2027-03-09']))->assertOk();
        $this->assertSame(['transfer', 'leaver'], array_column($oman->json('data'), 'type'));
    }

    public function test_payroll_inputs_only_for_checked_runs_the_client_fully_reaches(): void
    {
        $draft = HrPayrollRun::factory()->create(['company_id' => $this->gulf->id, 'month' => 1]);
        $checked = HrPayrollRun::factory()->create(['company_id' => $this->gulf->id, 'month' => 2, 'status' => HrPayrollRun::CHECKED]);
        $omanRun = HrPayrollRun::factory()->create(['company_id' => $this->oman->id, 'month' => 2, 'status' => HrPayrollRun::LOCKED]);
        HrPayrollRunLine::query()->create(['run_id' => $checked->id, 'user_id' => $this->inGulf->id, 'employee_no' => 'AE-0001', 'currency' => 'USD', 'basic' => '3000', 'gross' => '4000', 'days_in_month' => 28, 'days_paid' => 28]);
        $gulfPayroll = $this->issue([ApiClients::READ_PAYROLL_INPUTS], ['level' => HrAccessGrant::COMPANY, 'company_id' => $this->gulf->id])['plain'];

        $runs = $this->api($gulfPayroll, route('api.hr.v1.payroll-runs'))->assertOk()->json('data');
        $this->assertSame([$checked->id], array_column($runs, 'id'));

        $this->api($gulfPayroll, route('api.hr.v1.payroll-inputs', $checked))->assertOk()
            ->assertJsonPath('data.0.basic', '3000.00')
            ->assertJsonPath('data.0.gross', '4000.00')
            ->assertJsonPath('run.id', $checked->id);
        $this->api($gulfPayroll, route('api.hr.v1.payroll-inputs', $draft))->assertNotFound();
        $this->api($gulfPayroll, route('api.hr.v1.payroll-inputs', $omanRun))->assertNotFound();

        $this->assertTrue(AuditLog::query()->where('action', 'hr_api_payroll_inputs_read')->where('entity_id', (string) $checked->id)->exists());
    }

    public function test_each_client_has_its_own_rate_limit(): void
    {
        $busy = $this->issue([ApiClients::READ_ORGANISATION])['plain'];
        $quiet = $this->issue([ApiClients::READ_ORGANISATION])['plain'];
        for ($i = 0; $i < 120; $i++) {
            $this->api($busy, route('api.hr.v1.organisation'))->assertOk();
        }

        $this->api($busy, route('api.hr.v1.organisation'))->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests')->assertHeader('Retry-After');
        $this->api($quiet, route('api.hr.v1.organisation'))->assertOk();
    }

    public function test_an_unknown_address_answers_in_the_same_error_shape_and_no_session_is_started(): void
    {
        $plain = $this->issue([ApiClients::READ_PEOPLE])['plain'];

        $this->api($plain, '/api/hr/v1/nothing-here')->assertNotFound()->assertJsonPath('error.code', 'not_found');
        $response = $this->api($plain, route('api.hr.v1.people.index'))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertNull($response->headers->getCookies()[0] ?? null);
    }

    private function staffIn(HrCompany $company, string $name, string $number): User
    {
        $user = User::factory()->role(Role::Employee)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'employee_no' => $number, 'joined_on' => '2024-01-01', 'date_of_birth' => '1990-05-05', 'nationality' => 'Omani']);
        EmployeePay::factory()->create(['user_id' => $user->id, 'basic' => '3000.00', 'housing' => '1000.00']);

        return $user->fresh();
    }

    /**
     * @param  list<string>  $scopes
     * @param  array{level: string, country?: string|null, company_id?: int|null}  $limit
     * @return array{client: HrApiClient, plain: string}
     */
    private function issue(array $scopes, array $limit = ['level' => HrAccessGrant::GROUP], ?int $days = null): array
    {
        return app(ApiClients::class)->create('SAMPLE client', $scopes, $limit, $days, $this->admin);
    }

    /**
     * @param  array<string, string>  $server
     * @param  array<string, mixed>  $body
     */
    private function api(string $plain, string $url, array $server = [], string $method = 'GET', array $body = []): TestResponse
    {
        return $this->withServerVariables($server)->json($method, $url, $body, ['Authorization' => 'Bearer '.$plain]);
    }
}
