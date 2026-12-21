<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Branding\Branding;
use App\Hr\Access\HrScopes;
use App\Hr\Reports\BulkUpload;
use App\Hr\Reports\Workforce;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrReportSchedule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Reports page, the employee master, pay cost, schedules and the CSV upload for group HR, country HR and a
 * country manager, on a group of three companies in two countries: SAMPLE Gulf with its Abu Dhabi branch in the UAE,
 * and SAMPLE Oman.
 */
class ReportsScopeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $branch;

    private HrCompany $oman;

    private User $groupHr;

    private User $aeHr;

    private User $omHr;

    private User $omViewer;

    private User $inGulf;

    private User $inOman;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-04-14 06:00:00', 'UTC'));

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE', 'currency' => 'AED']);
        $this->branch = HrCompany::factory()->branchOf($this->gulf)->create(['name' => 'SAMPLE Gulf Abu Dhabi']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM', 'currency' => 'OMR']);

        // Group HR has no grant and no company. Everyone else is placed: 4 in Gulf, 2 in the branch, 6 in Oman.
        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        $this->aeHr = $this->staffIn($this->gulf, 'Aisha AE HR', Role::HumanResources);
        HrAccessGrant::factory()->holder($this->aeHr)->country('AE')->create();
        $this->omHr = $this->staffIn($this->oman, 'Omar OM HR', Role::HumanResources);
        HrAccessGrant::factory()->holder($this->omHr)->country('OM')->create();
        $this->omViewer = $this->staffIn($this->oman, 'Vera OM Manager');
        HrAccessGrant::factory()->holder($this->omViewer)->country('OM')->viewer()->create();

        $this->inGulf = $this->staffIn($this->gulf, 'Gus Gulf', joined: '2027-04-02');
        $this->staffIn($this->gulf, 'Gail Gulf');
        $this->staffIn($this->gulf, 'Gwen Gulf', left: '2027-03-31');
        $this->staffIn($this->branch, 'Bilal Branch');
        $this->staffIn($this->branch, 'Bea Branch');
        $this->inOman = $this->staffIn($this->oman, 'Ola Oman', joined: '2027-04-05');

        foreach (['Otto Oman', 'Odile Oman', 'Oren Oman'] as $name) {
            $this->staffIn($this->oman, $name);
        }
    }

    private function staffIn(HrCompany $company, string $name, Role $role = Role::Employee, string $joined = '2025-01-01', ?string $left = null): User
    {
        $user = User::factory()->role($role)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'joined_on' => $joined, 'left_on' => $left]);

        return $user->load('employeeProfile');
    }

    private function workforce(): Workforce
    {
        return app(Workforce::class);
    }

    public function test_group_country_hr_and_a_country_manager_each_count_only_their_people(): void
    {
        $today = CarbonImmutable::parse('2027-04-14', 'UTC');

        // Group: 1 unplaced + 5 employed in the UAE (Gwen left) + 6 in Oman.
        $this->assertSame(12, $this->workforce()->forActor($this->groupHr)->headcount($today));
        $this->assertSame(5, $this->workforce()->forActor($this->aeHr)->headcount($today));
        $this->assertSame(6, $this->workforce()->forActor($this->omViewer)->headcount($today));

        $ae = $this->workforce()->forActor($this->aeHr);
        $this->assertSame(['SAMPLE Gulf'], array_keys($ae->monthlyBy('company', $today)));
        $this->assertSame(['SAMPLE Gulf', 'SAMPLE Gulf Abu Dhabi'], array_keys($ae->monthlyBy('branch', $today)));
        $this->assertSame(['AE'], array_keys($ae->monthlyBy('country', $today)));
        $this->assertSame(5, $ae->monthlyBy('company', $today)['SAMPLE Gulf']['headcount'][11]);
        $this->assertSame(1, $ae->monthlyBy('company', $today)['SAMPLE Gulf']['leavers']);
        $this->assertSame(['company' => (string) $this->gulf->id], $ae->monthlyBy('company', $today)['SAMPLE Gulf']['filter']);

        $group = $this->workforce()->forActor($this->groupHr)->dashboard($today);
        $this->assertSame(12, $group['headcount']);
        $this->assertSame(['AE', 'Not set', 'OM'], array_column($group['countries'], 'country'));
        $this->assertSame([5, 1, 6], array_column($group['countries'], 'headcount'));
        $this->assertSame([['id' => $this->branch->id, 'name' => 'SAMPLE Gulf Abu Dhabi', 'headcount' => 2]], $group['countries'][0]['companies'][0]['branches']);
        $this->assertSame([2, 1], [$group['joiners_month'], $group['leavers_year']]);

        $viewer = $this->workforce()->forActor($this->omViewer)->dashboard($today);
        $this->assertSame(['OM'], array_column($viewer['countries'], 'country'));
        $this->assertSame([1, 0], [$viewer['joiners_month'], $viewer['leavers_year']]);
    }

    public function test_the_reports_page_shows_each_reader_their_own_figures_and_a_viewer_reads_only(): void
    {
        $this->actingAsStaff($this->groupHr)->get(route('hr.reports.index'))->assertOk()
            ->assertSee('At a glance today')->assertSee('SAMPLE Oman')->assertSee('SAMPLE Gulf Abu Dhabi')
            ->assertSee('Employee master')->assertSee('Scheduled reports');

        $this->actingAsStaff($this->aeHr)->get(route('hr.reports.index'))->assertOk()
            ->assertSee('Headcount: 5')->assertSee('SAMPLE Gulf')->assertDontSee('SAMPLE Oman')
            ->assertSee('The figures cover only the people you look after.');

        $this->actingAsStaff($this->omViewer)->get(route('hr.reports.index'))->assertOk()
            ->assertSee('Headcount: 6')->assertSee('SAMPLE Oman')->assertDontSee('SAMPLE Gulf')
            ->assertDontSee('Employee master')->assertDontSee('Scheduled reports')->assertDontSee('Upload employee files');
        $this->actingAsStaff($this->omViewer)->get(route('hr.reports.master'))->assertForbidden();
        $this->actingAsStaff($this->omViewer)->get(route('hr.reports.upload'))->assertForbidden();
        $this->actingAsStaff($this->omViewer)->post(route('hr.reports.schedules.store'), ['report_key' => 'monthly_headcount', 'frequency' => 'monthly', 'recipient_ids' => [$this->omViewer->id]])->assertForbidden();
    }

    public function test_the_employee_master_lists_only_the_people_looked_after_and_pay_only_where_pay_is_open(): void
    {
        EmployeePay::factory()->create(['user_id' => $this->inGulf->id, 'effective_on' => '2027-04-02', 'currency' => 'AED', 'basic' => '9100.00', 'housing' => '0.00']);
        EmployeePay::factory()->create(['user_id' => $this->inOman->id, 'effective_on' => '2027-04-05', 'currency' => 'OMR', 'basic' => '800.00', 'housing' => '0.00']);

        $this->actingAsStaff($this->aeHr)->get(route('hr.reports.master'))->assertOk()
            ->assertSee('5 people as at')->assertSee('Gus Gulf')->assertSee('Bea Branch')->assertDontSee('Ola Oman')->assertDontSee('Gina Group');

        // Country HR without pay opened: the columns are there, the amounts and bank details are blank.
        $this->actingAsStaff($this->aeHr)->get(route('hr.reports.master', ['sensitive' => 1]))->assertOk()
            ->assertSee('Basic pay')->assertDontSee('9100.00');

        HrAccessGrant::query()->where('user_id', $this->aeHr->id)->update(['sees_pay' => true]);
        app(HrScopes::class)->forget();
        $csv = $this->actingAsStaff($this->aeHr)->get(route('hr.reports.master.download', ['sensitive' => 1]))->assertOk()->streamedContent();
        $this->assertStringContainsString('9100.00', $csv);
        $this->assertStringNotContainsString('800.00', $csv);
        $this->assertStringNotContainsString('Ola Oman', $csv);

        $this->actingAsStaff($this->groupHr)->get(route('hr.reports.master'))->assertOk()->assertSee('12 people as at');
    }

    public function test_pay_cost_is_totalled_per_company_and_currency_for_the_pay_scope_only(): void
    {
        EmployeePay::factory()->create(['user_id' => $this->inGulf->id, 'effective_on' => '2027-04-02', 'currency' => 'AED', 'basic' => '9000.00', 'housing' => '1000.00']);
        EmployeePay::factory()->create(['user_id' => $this->aeHr->id, 'effective_on' => '2026-01-01', 'currency' => 'AED', 'basic' => '100.00', 'housing' => '0.00']);
        EmployeePay::factory()->create(['user_id' => $this->aeHr->id, 'effective_on' => '2027-01-01', 'currency' => 'AED', 'basic' => '5000.00', 'housing' => '0.00']);
        EmployeePay::factory()->create(['user_id' => $this->inOman->id, 'effective_on' => '2027-04-05', 'currency' => 'OMR', 'basic' => '800.00', 'housing' => '0.00']);
        $today = CarbonImmutable::parse('2027-04-14', 'UTC');

        $group = $this->workforce()->forActor($this->groupHr)->payCost($today, app(HrScopes::class)->pay($this->groupHr));
        $this->assertSame([
            ['company_id' => $this->gulf->id, 'company' => 'SAMPLE Gulf', 'country' => 'AE', 'currency' => 'AED', 'people' => 2, 'total' => 15000.0],
            ['company_id' => $this->oman->id, 'company' => 'SAMPLE Oman', 'country' => 'OM', 'currency' => 'OMR', 'people' => 1, 'total' => 800.0],
        ], $group);

        $this->assertSame([], $this->workforce()->forActor($this->aeHr)->payCost($today, app(HrScopes::class)->pay($this->aeHr)));
        $this->actingAsStaff($this->groupHr)->get(route('hr.reports.index'))->assertOk()->assertSee('Monthly pay cost by company')->assertSee('OMR');
        $this->actingAsStaff($this->aeHr)->get(route('hr.reports.index'))->assertOk()->assertDontSee('Monthly pay cost by company');
    }

    public function test_each_schedule_recipient_is_told_their_own_figures_and_a_schedule_belongs_to_its_maker(): void
    {
        $this->actingAsStaff($this->aeHr)->post(route('hr.reports.schedules.store'), [
            'report_key' => 'monthly_headcount', 'frequency' => 'monthly', 'recipient_ids' => [$this->groupHr->id, $this->aeHr->id, $this->omViewer->id],
        ])->assertSessionHas('hr_status');
        $schedule = HrReportSchedule::query()->sole();
        $this->assertSame([$this->groupHr->id, $this->aeHr->id, $this->omViewer->id], $schedule->recipient_ids);

        $this->actingAsStaff($this->groupHr)->get(route('hr.reports.index'))->assertSee('Scheduled reports (1)');
        $this->actingAsStaff($this->omHr)->get(route('hr.reports.index'))->assertSee('Scheduled reports (0)');
        $this->actingAsStaff($this->omHr)->delete(route('hr.reports.schedules.destroy', $schedule))->assertForbidden();

        $this->artisan('hr:reports')->expectsOutput('3 report notices sent.')->assertSuccessful();

        // As at 31 March (Gwen's last day, before Gus and Ola joined) the UAE counts 5 and Oman 5; group HR gets no figure.
        $this->assertSame('For March 2027.', $this->groupHr->notifications()->sole()->data['body']);
        $this->assertSame('For March 2027. For the people you look after: headcount 5.', $this->aeHr->notifications()->sole()->data['body']);
        $this->assertSame('For March 2027. For the people you look after: headcount 5.', $this->omViewer->notifications()->sole()->data['body']);

        $this->actingAsStaff($this->groupHr)->delete(route('hr.reports.schedules.destroy', $schedule))->assertSessionHas('hr_status', 'The schedule is removed.');
    }

    public function test_an_upload_row_for_someone_outside_the_scope_is_a_row_problem_and_is_never_saved(): void
    {
        $upload = app(BulkUpload::class);
        $rows = [
            ['row' => 2, 'cells' => ['email' => $this->inOman->email, 'designation' => 'Driver']],
            ['row' => 3, 'cells' => ['email' => $this->inGulf->email, 'designation' => 'Team lead']],
            ['row' => 4, 'cells' => ['email' => $this->inGulf->email.'x', 'designation' => 'Nobody']],
        ];
        $rows[] = ['row' => 5, 'cells' => ['email' => User::query()->where('name', 'Gail Gulf')->value('email'), 'company' => 'SAMPLE Oman']];

        $checked = $upload->check('changes', $rows, $this->aeHr);
        $problems = collect($checked['errors'])->mapWithKeys(fn (array $error): array => [$error['row'].':'.$error['column'] => $error['problem']]);
        $this->assertSame('No '.app(Branding::class)->productName().' account with this email', $problems['2:email']);
        $this->assertSame('This company is outside the people you look after.', $problems['5:company']);
        $this->assertSame([$this->inGulf->id], array_column($checked['changes'], 'user_id'));

        $applied = $upload->apply('changes', $rows, $this->aeHr);
        $this->assertSame(1, $applied['saved']);
        $this->assertNull($this->inOman->employeeProfile->fresh()->designation);
        $this->assertSame('Team lead', $this->inGulf->employeeProfile->fresh()->designation);
    }

    public function test_the_reports_page_runs_the_same_number_of_queries_for_300_people_as_for_a_few(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAsStaff($this->groupHr)->get(route('hr.reports.index'))->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $few = $count();

        foreach (User::factory()->count(300)->create() as $index => $person) {
            EmployeeProfile::query()->create(['user_id' => $person->id, 'company_id' => [$this->gulf->id, $this->branch->id, $this->oman->id][$index % 3], 'joined_on' => '2026-0'.(1 + $index % 9).'-01']);
            EmployeePay::factory()->create(['user_id' => $person->id, 'effective_on' => '2026-01-01', 'currency' => 'USD', 'basic' => '1000.00', 'housing' => '0.00']);
        }

        $many = $count();

        $this->assertLessThanOrEqual($few + 2, $many, 'The Reports page must not query once per person.');
        $this->assertLessThan(120, $many);
    }
}
