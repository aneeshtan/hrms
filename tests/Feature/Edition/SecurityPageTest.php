<?php

namespace Tests\Feature\Edition;

use App\Audit\AuditLogger;
use App\Auth\Role;
use App\Edition\SecurityControls;
use App\Hr\Access\HrScopes;
use App\Hr\DocumentKind;
use App\Hr\LeaveStatus;
use App\Hr\LeaveType;
use App\Models\AuditLog;
use App\Models\EmployeeDocument;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrRequest;
use App\Models\HrRequestReply;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * The Security and data page: only administrators and HR for the whole group open it, its values come
 * from the running configuration, the audit log is filtered, paged and exported without secrets, the controls summary
 * claims no certification, and a person's data export is scoped and audited.
 */
class SecurityPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $admin;

    private User $groupHr;

    private User $companyHr;

    private HrCompany $gulf;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->role(Role::Administrator)->create(['name' => 'Ada Admin']);
        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        HrAccessGrant::factory()->holder($this->groupHr)->create();
        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->companyHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Cora Company']);
        HrAccessGrant::factory()->holder($this->companyHr)->company($this->gulf)->create();
    }

    public function test_only_administrators_and_group_hr_open_it(): void
    {
        $employee = User::factory()->role(Role::Employee)->create();

        $this->actingAsStaff($this->admin)->get(route('hr.security.index'))->assertOk()->assertSee('Security and data');
        $this->actingAsStaff($this->groupHr)->get(route('hr.security.audit'))->assertOk();
        $this->actingAsStaff($this->companyHr)->get(route('hr.security.index'))->assertForbidden();
        $this->actingAsStaff($this->companyHr)->get(route('hr.security.audit.export'))->assertForbidden();
        $this->actingAsStaff($this->companyHr)->get(route('hr.security.summary'))->assertForbidden();
        $this->actingAsStaff($this->companyHr)->post(route('hr.security.person-data'), ['email' => $employee->email])->assertForbidden();
        $this->actingAsStaff($employee)->get(route('hr.security.index'))->assertForbidden();

        $this->actingAsStaff($this->groupHr)->get(route('hr.index'))->assertOk()->assertSee(route('hr.security.index'), false);
        $this->actingAsStaff($this->companyHr)->get(route('hr.index'))->assertOk()->assertDontSee(route('hr.security.index'), false);
    }

    public function test_the_page_reads_the_running_configuration_and_names_no_secret(): void
    {
        config([
            'hr.auth.password_min_length' => 12,
            'session.lifetime' => 90,
            'hr.auth.absolute_session_minutes' => 600,
            'app.url' => 'https://people.acme.example',
            'hr.hosting_region' => '',
        ]);

        $response = $this->actingAsStaff($this->admin)->get(route('hr.security.index'))->assertOk()
            ->assertSee('At least 12 characters')
            ->assertSee('After 90 minutes without activity')
            ->assertSee('10 hours after signing in')
            ->assertSee('At most 5 password attempts a minute')
            ->assertSee('After 10 wrong codes')
            ->assertSee('people.acme.example')
            ->assertSee('Not stated by the operator')
            ->assertSee('employee_profiles')
            ->assertSee('bank_account')
            ->assertDontSee('mailboxes')
            ->assertSee('Key in use: &quot;test1&quot;', false);

        $content = (string) $response->getContent();
        $this->assertStringNotContainsString('AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=', $content, 'No key is ever shown.');
        $this->assertDoesNotMatchRegularExpression('/certified|ISO 27001|SOC 2/i', $content);

        config(['hr.hosting_region' => 'AWS Bahrain (me-south-1)']);
        $this->actingAsStaff($this->admin)->get(route('hr.security.index'))->assertSee('AWS Bahrain (me-south-1) (as stated by the operator)');
    }

    public function test_access_counts_cover_administrators_group_hr_and_the_rest(): void
    {
        User::factory()->role(Role::Administrator)->pendingSetup()->create();
        $viewer = User::factory()->role(Role::Employee)->create();
        HrAccessGrant::factory()->holder($viewer)->country('AE')->viewer()->create();

        $controls = app(SecurityControls::class)->access();

        $this->assertSame(2, $controls['administrators']);
        $this->assertSame(1, $controls['group_hr']);
        $this->assertSame(1, $controls['other_hr']);
        $this->assertSame(1, $controls['viewers']);
        $this->assertSame(1, $controls['pending_setup']);
    }

    public function test_the_audit_log_filters_pages_and_redacts(): void
    {
        $logger = app(AuditLogger::class);
        AuditLog::query()->insert([
            'user_id' => $this->admin->id, 'action' => 'imported_setting', 'entity_type' => 'setting', 'entity_id' => 'x',
            'after' => json_encode(['api_key' => 'sk-live-should-never-show', 'label' => 'Visible label']), 'created_at' => now()->subDays(40),
        ]);
        $logger->record('hr_company_saved', $this->groupHr, 'hr_company', $this->gulf->id, ['name' => 'Old'], ['name' => 'SAMPLE Gulf']);
        foreach (range(1, 55) as $index) {
            $logger->record('leave_requested', $this->companyHr, 'leave_request', $index);
        }

        $this->actingAsStaff($this->admin)->get(route('hr.security.audit'))->assertOk()
            ->assertSee('leave requested')->assertSee('page=2', false);

        $this->actingAsStaff($this->admin)->get(route('hr.security.audit', ['who' => 'gina', 'action' => 'hr_company_saved']))->assertOk()
            ->assertSee('<td>hr company saved</td>', false)->assertSee('SAMPLE Gulf')->assertDontSee('<td>leave requested</td>', false);

        $this->actingAsStaff($this->admin)->get(route('hr.security.audit', ['from' => now()->subDays(41)->toDateString(), 'to' => now()->subDays(39)->toDateString()]))->assertOk()
            ->assertSee('Visible label')->assertSee('[redacted]')->assertDontSee('sk-live-should-never-show')->assertDontSee('<td>hr company saved</td>', false);

        $this->actingAsStaff($this->admin)->get(route('hr.security.audit', ['from' => 'yesterday']))->assertSessionHasErrors('from');
    }

    public function test_changed_values_are_shown_only_to_those_who_see_everyones_pay(): void
    {
        app(AuditLogger::class)->record('employee_pay_recorded', $this->admin, 'user', 7, null, ['basic' => '98765']);

        $this->actingAsStaff($this->admin)->get(route('hr.security.audit'))->assertOk()->assertSee('98765');
        $this->actingAsStaff($this->groupHr)->get(route('hr.security.audit'))->assertOk()->assertSee('employee pay recorded')->assertDontSee('98765')
            ->assertSee('shown only to people who see everyone');

        $csv = $this->actingAsStaff($this->groupHr)->get(route('hr.security.audit.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString('employee_pay_recorded', $csv);
        $this->assertStringNotContainsString('98765', $csv);

        HrAccessGrant::query()->where('user_id', $this->groupHr->id)->update(['sees_pay' => true]);
        app(HrScopes::class)->forget();
        $this->actingAsStaff($this->groupHr)->get(route('hr.security.audit'))->assertOk()->assertSee('98765');
    }

    public function test_the_audit_export_is_a_csv_download_without_secrets_and_is_recorded(): void
    {
        app(AuditLogger::class)->record('hr_webhook_saved', $this->admin, 'hr_webhook_endpoint', 1, null, ['secret' => 'whsec_never', 'url' => 'https://hooks.example.com']);

        $response = $this->actingAsStaff($this->admin)->get(route('hr.security.audit.export', ['action' => 'hr_webhook_saved']))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $csv = $response->streamedContent();

        $this->assertStringContainsString('attachment; filename=audit-log-', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith("\u{FEFF}when_utc,who,who_email,action", $csv);
        $this->assertStringContainsString('hooks.example.com', $csv);
        $this->assertStringNotContainsString('whsec_never', $csv);
        $this->assertStringNotContainsString('.csv', route('hr.security.audit.export'));
        $this->assertTrue(AuditLog::query()->where('action', 'hr_audit_log_exported')->where('user_id', $this->admin->id)->exists());
    }

    public function test_the_controls_summary_prints_and_downloads_with_this_installs_values(): void
    {
        config(['app.url' => 'https://people.acme.example', 'hr.auth.password_min_length' => 14]);

        $this->actingAsStaff($this->groupHr)->get(route('hr.security.summary'))->assertOk()
            ->assertSee('Security controls summary')->assertSee('At least 14 characters')->assertSee('https://people.acme.example')
            ->assertSee('It is not a certification or an audit report.')->assertSee('hr-security-summary.js', false)
            ->assertSee(now()->timezone(config('app.timezone'))->format('j F Y'));

        $response = $this->actingAsStaff($this->groupHr)->get(route('hr.security.summary.download'))->assertOk();
        $this->assertMatchesRegularExpression('/attachment; filename="controls-summary-[a-z0-9-]+-\d{4}-\d{2}-\d{2}\.html"/', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringNotContainsString('<script', (string) $response->getContent());
        $this->assertDoesNotMatchRegularExpression('/certified|ISO 27001|SOC 2/i', (string) $response->getContent());
        $this->assertStringNotContainsString('.html', route('hr.security.summary.download'));
    }

    public function test_a_persons_data_export_holds_their_records_and_is_audited(): void
    {
        $person = User::factory()->role(Role::Employee)->create(['name' => 'Pat Person', 'email' => 'pat@example.com']);
        EmployeeProfile::query()->create(['user_id' => $person->id, 'company_id' => $this->gulf->id, 'personal_phone' => '+971 50 000 0000', 'bank_account' => '123456789']);
        LeaveRequest::query()->create(['user_id' => $person->id, 'type' => LeaveType::Annual, 'starts_on' => '2027-02-01', 'ends_on' => '2027-02-03', 'days' => 3, 'status' => LeaveStatus::Approved]);
        EmployeeDocument::query()->create(['user_id' => $person->id, 'kind' => DocumentKind::cases()[0], 'number' => 'P1234567', 'expires_on' => '2030-01-01']);
        $open = HrRequest::factory()->create(['user_id' => $person->id, 'subject' => 'Salary certificate', 'details' => 'For the bank', 'confidential' => false]);
        HrRequestReply::query()->create(['hr_request_id' => $open->id, 'user_id' => $this->groupHr->id, 'body' => 'Ready tomorrow', 'internal' => false]);
        HrRequestReply::query()->create(['hr_request_id' => $open->id, 'user_id' => $this->groupHr->id, 'body' => 'Internal note only', 'internal' => true]);
        HrRequest::factory()->create(['user_id' => $person->id, 'subject' => 'A private matter', 'details' => 'Grievance text', 'confidential' => true]);

        $response = $this->actingAsStaff($this->groupHr)->post(route('hr.security.person-data'), ['email' => 'PAT@example.com'])->assertOk()
            ->assertHeader('Content-Type', 'application/json; charset=UTF-8');
        $this->assertStringContainsString('attachment; filename="person-data-'.$person->id.'-', (string) $response->headers->get('Content-Disposition'));
        $data = json_decode((string) $response->getContent(), true);

        $this->assertSame('Pat Person', $data['account']['name']);
        $this->assertSame('+971 50 000 0000', $data['employee_file']['personal_phone']);
        $this->assertArrayNotHasKey('bank_account', $data['employee_file'], 'Group HR without pay does not get bank details.');
        $this->assertSame('SAMPLE Gulf', $data['employee_file']['company']);
        $this->assertSame('2027-02-01', $data['leave_requests'][0]['starts_on']);
        $this->assertSame('P1234567', $data['documents'][0]['number']);
        $requests = collect($data['requests'])->keyBy('subject');
        $this->assertSame('For the bank', $requests['Salary certificate']['details']);
        $this->assertSame(['Ready tomorrow'], array_column($requests['Salary certificate']['replies'], 'body'));
        $this->assertNull($requests['A private matter']['details']);
        $this->assertStringNotContainsString('Internal note only', (string) $response->getContent());
        $this->assertStringNotContainsString('Grievance text', (string) $response->getContent());

        $entry = AuditLog::query()->where('action', 'hr_person_data_exported')->sole();
        $this->assertSame($this->groupHr->id, $entry->user_id);
        $this->assertSame((string) $person->id, $entry->entity_id);
        $this->assertStringNotContainsString('+971', (string) json_encode($entry->context));

        $admin = $this->actingAsStaff($this->admin)->post(route('hr.security.person-data'), ['email' => 'pat@example.com'])->assertOk();
        $this->assertSame('123456789', json_decode((string) $admin->getContent(), true)['employee_file']['bank_account']);

        $this->actingAsStaff($this->groupHr)->post(route('hr.security.person-data'), ['email' => 'nobody@example.com'])
            ->assertRedirect()->assertSessionHasErrors('email');
    }
}
