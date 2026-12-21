<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\DocumentKind;
use App\Hr\LeaveDesk;
use App\Hr\LeaveType;
use App\Hr\Reports\EmployeeMaster;
use App\Hr\Reports\Workforce;
use App\Models\AuditLog;
use App\Models\EmployeeDocument;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrGrade;
use App\Models\HrReportSchedule;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/** The HR Reports page, the employee master, a manager's view of their team, and reports sent on a schedule. */
class ReportsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $manager;

    private User $person;

    private User $other;

    private HrCompany $company;

    private HrGrade $grade;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 14 April 2027 in Dubai.
        $this->travelTo(CarbonImmutable::parse('2027-04-14 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->manager = User::factory()->role(Role::Employee)->create(['name' => 'Mona Manager']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff', 'reports_to_id' => $this->manager->id]);
        $this->other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other']);

        $this->company = HrCompany::factory()->create(['name' => 'Westwind Gulf', 'country' => 'AE']);
        $this->grade = HrGrade::factory()->create(['code' => 'C', 'name' => 'Grade C']);

        // Sami joined on 10 January 2027; Omar joined in June 2026 and left on 15 March 2027.
        EmployeeProfile::factory()->create([
            'user_id' => $this->person->id, 'employee_no' => 'AE0001', 'joined_on' => '2027-01-10', 'probation_ends_on' => '2027-05-04',
            'company_id' => $this->company->id, 'grade_id' => $this->grade->id, 'designation' => 'Sales executive',
            'nationality' => 'Jordanian', 'date_of_birth' => '1990-02-03', 'bank_name' => 'Gulf Bank', 'bank_account' => 'AE070331234567890123456',
        ]);
        EmployeeProfile::factory()->create([
            'user_id' => $this->other->id, 'employee_no' => 'AE0002', 'joined_on' => '2026-06-01', 'left_on' => '2027-03-15', 'exit_type' => 'resignation',
            'employment_type' => 'consultant',
        ]);
    }

    private function workforce(): Workforce
    {
        return app(Workforce::class);
    }

    public function test_a_person_counts_as_employed_from_the_day_they_join_to_their_last_working_day(): void
    {
        $workforce = $this->workforce();
        $day = fn (string $date): CarbonImmutable => CarbonImmutable::parse($date, 'UTC');

        $this->assertFalse($workforce->employedOn($this->person->load('employeeProfile'), $day('2027-01-09')));
        $this->assertTrue($workforce->employedOn($this->person, $day('2027-01-10')));
        $this->assertTrue($workforce->employedOn($this->other->load('employeeProfile'), $day('2027-03-15')));
        $this->assertFalse($workforce->employedOn($this->other, $day('2027-03-16')));
        $this->assertTrue($workforce->hadLeftBy($this->other, $day('2027-03-16')));

        // With no joining date on file, the account being active is what counts.
        $this->assertTrue($workforce->employedOn($this->hr->load('employeeProfile'), $day('2020-01-01')));
        $disabled = User::factory()->role(Role::Employee)->create(['is_active' => false])->load('employeeProfile');
        $this->assertFalse($workforce->employedOn($disabled, $day('2027-04-14')));
        $this->assertTrue($workforce->hadLeftBy($disabled, $day('2027-04-14')));

        $this->assertSame(3, $workforce->headcount(LeaveDesk::today()));
        $this->assertSame(4, $workforce->headcount($day('2027-02-28')));
    }

    public function test_monthly_headcount_joiners_leavers_and_attrition_cover_the_last_twelve_months(): void
    {
        $monthly = $this->workforce()->monthly(LeaveDesk::today());

        $this->assertCount(12, $monthly);
        $this->assertSame(['May 2026', 'Apr 2027'], [$monthly[0]['label'], $monthly[11]['label']]);
        $this->assertSame([2, 3, 3, 3, 3, 3, 3, 3, 4, 4, 3, 3], array_column($monthly, 'headcount'));
        $this->assertSame([0, 1, 0, 0, 0, 0, 0, 0, 1, 0, 0, 0], array_column($monthly, 'joiners'));
        $this->assertSame([0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 1, 0], array_column($monthly, 'leavers'));

        // One leaver over an average headcount of 37 / 12.
        $this->assertSame(['leavers' => 1, 'average' => 3.1, 'rate' => 32.4], $this->workforce()->attrition(LeaveDesk::today()));

        $byCompany = $this->workforce()->monthlyBy('company', LeaveDesk::today());
        $this->assertSame(['Not set', 'Westwind Gulf'], array_keys($byCompany));
        $this->assertSame([0, 0, 0, 0, 0, 0, 0, 0, 1, 1, 1, 1], $byCompany['Westwind Gulf']['headcount']);
        $this->assertSame([1, 0], [$byCompany['Westwind Gulf']['joiners'], $byCompany['Westwind Gulf']['leavers']]);
        $this->assertSame(1, $byCompany['Not set']['leavers']);
        $this->assertSame(['AE', 'Not set'], array_keys($this->workforce()->monthlyBy('country', LeaveDesk::today())));
        $this->assertSame(['Not set'], array_keys($this->workforce()->monthlyBy('department', LeaveDesk::today())));
    }

    public function test_leave_documents_grades_and_employment_types_are_counted(): void
    {
        LeaveRequest::factory()->approved()->create(['user_id' => $this->person->id, 'type' => LeaveType::Annual, 'starts_on' => '2027-02-01', 'ends_on' => '2027-02-03', 'days' => 3]);
        LeaveRequest::factory()->approved()->create(['user_id' => $this->manager->id, 'type' => LeaveType::Sick, 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-01', 'days' => 0.5]);
        LeaveRequest::factory()->approved()->create(['user_id' => $this->person->id, 'type' => LeaveType::Annual, 'starts_on' => '2026-12-20', 'ends_on' => '2026-12-21', 'days' => 2]);
        LeaveRequest::factory()->create(['user_id' => $this->person->id, 'type' => LeaveType::Annual, 'starts_on' => '2027-06-01', 'ends_on' => '2027-06-01', 'days' => 1]);

        $this->assertSame(['Annual leave' => 3.0, 'Sick leave' => 0.5], $this->workforce()->leaveTaken(2027));
        $this->assertSame(['Annual leave' => 3.0], $this->workforce()->leaveTaken(2027, [$this->person->id]));

        EmployeeDocument::factory()->create(['user_id' => $this->person->id, 'kind' => DocumentKind::Visa, 'expires_on' => '2027-05-01']);
        EmployeeDocument::factory()->create(['user_id' => $this->manager->id, 'kind' => DocumentKind::Visa, 'expires_on' => '2027-06-13']);
        EmployeeDocument::factory()->create(['user_id' => $this->hr->id, 'kind' => DocumentKind::Passport, 'expires_on' => '2027-06-14']);
        EmployeeDocument::factory()->create(['user_id' => $this->other->id, 'kind' => DocumentKind::Passport, 'expires_on' => '2027-05-01']);

        $expiring = $this->workforce()->expiringDocuments(LeaveDesk::today());
        $this->assertCount(1, $expiring);
        $this->assertSame(['Visa / work permit', 2, '2027-05-01'], [$expiring[0]['kind'], $expiring[0]['count'], $expiring[0]['earliest']->toDateString()]);

        $this->assertSame(['C · Grade C' => 1, 'Not set' => 2], $this->workforce()->byGrade(LeaveDesk::today()));
        $this->assertSame(['Employee' => 3], $this->workforce()->byEmploymentType(LeaveDesk::today()));
        $this->assertSame(['Employee' => 3, 'Consultant' => 1], $this->workforce()->byEmploymentType(CarbonImmutable::parse('2027-03-01', 'UTC')));
    }

    public function test_hr_sees_every_report_and_staff_with_no_reports_cannot_open_the_page(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.reports.index'))->assertForbidden();
        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()->assertDontSee(route('hr.reports.index'));
        $this->actingAsStaff($this->person)->get(route('hr.reports.master'))->assertForbidden();
        $this->actingAsStaff($this->person)->get(route('hr.reports.master.download'))->assertForbidden();

        $this->actingAsStaff($this->hr)->get(route('hr.index'))->assertOk()->assertSee(route('hr.reports.index'));
        $this->actingAsStaff($this->hr)->get(route('hr.reports.index'))->assertOk()
            ->assertSee('Headcount: 3')
            ->assertSee('Joiners and leavers')
            ->assertSee('32.4%')
            ->assertSee('By company')->assertSee('Westwind Gulf')
            ->assertSee('By country')->assertSee('By department')
            ->assertSee('Headcount by grade and employment type')
            ->assertSee('Leave taken in 2027')
            ->assertSee('Documents expiring in the next 60 days')
            ->assertSee('Scheduled reports (0)')
            ->assertSee('<svg', false)
            ->assertDontSee('My team');

        // The same page as at an earlier day; a day after today is read as today.
        $this->actingAsStaff($this->hr)->get(route('hr.reports.index', ['as_at' => '2027-02-28']))->assertOk()->assertSee('Headcount: 4')->assertSee('Leave taken in 2027');
        $this->actingAsStaff($this->hr)->get(route('hr.reports.index', ['as_at' => '2028-01-01']))->assertOk()->assertSee('Headcount: 3');
        $this->actingAsStaff($this->hr)->get(route('hr.reports.index', ['as_at' => 'yesterday']))->assertSessionHasErrors('as_at');
    }

    public function test_a_manager_sees_only_their_own_team(): void
    {
        $outsider = User::factory()->role(Role::Employee)->create(['name' => 'Olga Outsider', 'reports_to_id' => $this->hr->id]);
        EmployeeProfile::factory()->create(['user_id' => $outsider->id, 'joined_on' => '2027-03-01', 'probation_ends_on' => '2027-05-01']);
        LeaveRequest::factory()->approved()->create(['user_id' => $this->person->id, 'type' => LeaveType::Sick, 'starts_on' => '2027-04-20', 'ends_on' => '2027-04-22', 'days' => 3]);
        LeaveRequest::factory()->approved()->create(['user_id' => $this->person->id, 'starts_on' => '2027-07-01', 'ends_on' => '2027-07-02', 'days' => 2]);
        LeaveRequest::factory()->approved()->create(['user_id' => $outsider->id, 'starts_on' => '2027-04-20', 'ends_on' => '2027-04-20', 'days' => 1]);
        EmployeePay::factory()->create(['user_id' => $this->person->id, 'basic' => '7777.00']);

        $team = $this->workforce()->team($this->manager, LeaveDesk::today());
        $this->assertSame(1, $team['headcount']);
        $this->assertSame([['name' => 'Sami Staff', 'period' => '20 Apr – 22 Apr 2027']], $team['on_leave']);
        $this->assertSame(['Sami Staff'], array_column($team['probations'], 'name'));
        $this->assertSame([['name' => 'Sami Staff', 'days' => 5.0]], $team['leave_taken']);

        $this->actingAsStaff($this->manager)->get(route('hr.index'))->assertOk()->assertSee(route('hr.reports.index'));
        $this->actingAsStaff($this->manager)->get(route('hr.reports.index', ['as_at' => '2027-02-28']))->assertOk()
            ->assertSee('My team (1)')
            ->assertSee('Sami Staff')
            ->assertSee('20 Apr – 22 Apr 2027')
            ->assertSee('4 May 2027')
            ->assertDontSee('Sick')
            ->assertDontSee('Olga Outsider')
            ->assertDontSee('Omar Other')
            ->assertDontSee('7777')
            ->assertDontSee('Headcount:')
            ->assertDontSee('Scheduled reports')
            ->assertDontSee('Employee master')
            ->assertDontSee('By company');

        $this->actingAsStaff($this->manager)->get(route('hr.reports.master'))->assertForbidden();
        $this->actingAsStaff($this->manager)->get(route('hr.reports.upload'))->assertForbidden();
        $this->actingAsStaff($this->manager)->post(route('hr.reports.schedules.store'), ['report_key' => 'monthly_headcount', 'frequency' => 'monthly', 'recipient_ids' => [$this->manager->id]])->assertForbidden();

        // HR with people reporting to them sees both.
        $this->actingAsStaff($this->hr)->get(route('hr.reports.index'))->assertOk()->assertSee('My team (1)')->assertSee('Olga Outsider')->assertSee('Headcount: 4');
    }

    public function test_the_employee_master_lists_people_as_at_a_date_and_by_filter(): void
    {
        $today = $this->actingAsStaff($this->hr)->get(route('hr.reports.master'))->assertOk()
            ->assertSee('3 people as at 14 Apr 2027')
            ->assertSee('Sami Staff')->assertSee('AE0001')->assertSee('Sales executive')->assertSee('Mona Manager')
            ->assertSee('Jordanian')->assertSee('1990-02-03')->assertSee('2027-05-04')
            ->assertDontSee('Omar Other');
        $this->assertSame(array_keys(EmployeeMaster::COLUMNS), array_keys($today->viewData('columns')));

        $this->actingAsStaff($this->hr)->get(route('hr.reports.master', ['as_at' => '2027-03-01']))->assertOk()
            ->assertSee('4 people as at 1 Mar 2027')->assertSee('Omar Other')->assertSee('Consultant');
        $this->actingAsStaff($this->hr)->get(route('hr.reports.master', ['as_at' => '2027-01-09']))->assertOk()
            ->assertSee('3 people')->assertDontSee('Sami Staff');
        $this->actingAsStaff($this->hr)->get(route('hr.reports.master', ['status' => 'left']))->assertOk()
            ->assertSee('1 person as at')->assertSee('Omar Other')->assertSee('Resignation')->assertDontSee('Sami Staff');
        $this->actingAsStaff($this->hr)->get(route('hr.reports.master', ['status' => 'all']))->assertOk()->assertSee('4 people');

        foreach ([['company_id' => $this->company->id], ['country' => 'ae'], ['grade_id' => $this->grade->id]] as $filter) {
            $this->actingAsStaff($this->hr)->get(route('hr.reports.master', $filter))->assertOk()->assertSee('1 person as at')->assertSee('Sami Staff')->assertDontSee('Hana HR</td>', false);
        }

        $this->actingAsStaff($this->hr)->get(route('hr.reports.master', ['employment_type' => 'consultant', 'status' => 'all']))->assertOk()->assertSee('1 person as at')->assertSee('Omar Other');
        $this->actingAsStaff($this->hr)->get(route('hr.reports.master', ['employment_type' => 'robot']))->assertSessionHasErrors('employment_type');
    }

    public function test_pay_and_bank_details_are_listed_only_when_asked_for_and_each_run_is_audited(): void
    {
        EmployeePay::factory()->create(['user_id' => $this->person->id, 'effective_on' => '2027-01-10', 'currency' => 'AED', 'basic' => '5000.00', 'housing' => '1500.00']);
        EmployeePay::factory()->create(['user_id' => $this->person->id, 'effective_on' => '2027-04-01', 'currency' => 'AED', 'basic' => '6000.00', 'housing' => '1500.00']);

        $this->actingAsStaff($this->hr)->get(route('hr.reports.master'))->assertOk()
            ->assertDontSee('Basic pay')->assertDontSee('6000.00')->assertDontSee('AE070331234567890123456')->assertDontSee('Gulf Bank');
        $this->assertSame(0, AuditLog::query()->where('action', EmployeeMaster::EXPORTED)->count());

        $this->actingAsStaff($this->hr)->get(route('hr.reports.master', ['sensitive' => 1, 'company_id' => $this->company->id]))->assertOk()
            ->assertSee('Basic pay')->assertSee('6000.00')->assertSee('7500.00')->assertSee('AED')
            ->assertSee('Gulf Bank')->assertSee('AE070331234567890123456');

        $entry = AuditLog::query()->where('action', EmployeeMaster::EXPORTED)->sole();
        $this->assertSame($this->hr->id, $entry->user_id);
        $this->assertSame(1, $entry->context['rows']);
        $this->assertSame('page', $entry->context['format']);
        $this->assertSame(['as_at' => '2027-04-14', 'status' => 'active', 'company_id' => $this->company->id], $entry->context['filter']);
        $this->assertStringNotContainsString('6000', (string) json_encode($entry->getAttributes()));

        // The pay shown is the one in force on the day asked for.
        $this->actingAsStaff($this->hr)->get(route('hr.reports.master', ['sensitive' => 1, 'as_at' => '2027-03-01']))->assertOk()->assertSee('5000.00')->assertDontSee('6000.00');
        $this->assertSame(2, AuditLog::query()->where('action', EmployeeMaster::EXPORTED)->count());

        $this->actingAsStaff($this->person)->get(route('hr.reports.master', ['sensitive' => 1]))->assertForbidden();
        $this->assertSame(2, AuditLog::query()->where('action', EmployeeMaster::EXPORTED)->count());
    }

    public function test_the_master_downloads_as_a_csv_file_that_excel_opens(): void
    {
        EmployeePay::factory()->create(['user_id' => $this->person->id, 'effective_on' => '2027-01-10', 'basic' => '5000.00', 'housing' => '0.00']);
        $this->person->employeeProfile()->update(['designation' => '=SUM(A1)']);

        $this->assertStringNotContainsString('.', (string) parse_url(route('hr.reports.master.download'), PHP_URL_PATH));

        $plain = $this->actingAsStaff($this->hr)->get(route('hr.reports.master.download'))->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename=employee-master-2027-04-14.csv');
        $csv = $plain->streamedContent();
        $this->assertStringStartsWith("\u{FEFF}".'"Employee no.",Name,Email,Company', $csv);
        $this->assertStringContainsString('AE0001,"Sami Staff"', $csv);
        $this->assertStringContainsString("'=SUM(A1)", $csv);
        $this->assertStringNotContainsString('Basic pay', $csv);
        $this->assertStringNotContainsString('Omar Other', $csv);
        $this->assertSame(0, AuditLog::query()->where('action', EmployeeMaster::EXPORTED)->count());

        $withPay = $this->actingAsStaff($this->hr)->get(route('hr.reports.master.download', ['sensitive' => 1, 'status' => 'all']))->assertOk()->streamedContent();
        $this->assertStringContainsString('"Basic pay","Gross pay",Currency,Bank,"Bank account"', $withPay);
        $this->assertStringContainsString('5000.00,5000.00,USD,"Gulf Bank",AE070331234567890123456', $withPay);
        $this->assertStringContainsString('Omar Other', $withPay);

        $entry = AuditLog::query()->where('action', EmployeeMaster::EXPORTED)->sole();
        $this->assertSame([4, 'csv'], [$entry->context['rows'], $entry->context['format']]);
    }

    public function test_hr_schedules_a_report_for_people_who_look_after_hr(): void
    {
        $this->actingAsStaff($this->person)->post(route('hr.reports.schedules.store'), ['report_key' => 'monthly_headcount', 'frequency' => 'monthly', 'recipient_ids' => [$this->person->id]])->assertForbidden();

        $this->actingAsStaff($this->hr)->post(route('hr.reports.schedules.store'), ['report_key' => 'payroll', 'frequency' => 'daily', 'recipient_ids' => [$this->hr->id]])
            ->assertSessionHasErrors(['report_key', 'frequency']);
        $this->actingAsStaff($this->hr)->post(route('hr.reports.schedules.store'), ['report_key' => 'monthly_headcount', 'frequency' => 'monthly'])->assertSessionHasErrors('recipient_ids');

        // Someone who does not look after HR cannot be sent company-wide figures.
        $this->actingAsStaff($this->hr)->post(route('hr.reports.schedules.store'), ['report_key' => 'monthly_headcount', 'frequency' => 'monthly', 'recipient_ids' => [$this->person->id]])
            ->assertSessionHas('hr_error', 'Choose at least one person who looks after HR to send the report to.');
        $this->assertSame(0, HrReportSchedule::query()->count());

        $this->actingAsStaff($this->hr)->post(route('hr.reports.schedules.store'), ['report_key' => 'monthly_headcount', 'frequency' => 'monthly', 'recipient_ids' => [$this->hr->id, $this->person->id]])
            ->assertRedirect(route('hr.reports.index').'#schedules')->assertSessionHas('hr_status', 'Monthly headcount is now sent every month.');

        $schedule = HrReportSchedule::query()->sole();
        $this->assertSame([[$this->hr->id], $this->hr->id, null], [$schedule->recipient_ids, $schedule->created_by, $schedule->last_sent_on]);
        $this->assertSame(1, AuditLog::query()->where('action', 'hr_report_schedule_added')->count());
        $this->actingAsStaff($this->hr)->get(route('hr.reports.index'))->assertOk()->assertSee('Scheduled reports (1)')->assertSee('Every month')->assertSee('Not yet');

        $this->actingAsStaff($this->person)->delete(route('hr.reports.schedules.destroy', $schedule))->assertForbidden();
        $this->actingAsStaff($this->hr)->delete(route('hr.reports.schedules.destroy', $schedule))->assertSessionHas('hr_status', 'The schedule is removed.');
        $this->assertSame(0, HrReportSchedule::query()->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'hr_report_schedule_removed')->count());
    }

    public function test_a_scheduled_report_reaches_the_bell_once_per_period_and_is_never_emailed(): void
    {
        $monthly = HrReportSchedule::factory()->create(['report_key' => 'monthly_headcount', 'recipient_ids' => [$this->hr->id, $this->person->id]]);
        $weekly = HrReportSchedule::factory()->weekly()->create(['report_key' => 'expiring_documents', 'recipient_ids' => [$this->hr->id]]);

        $this->artisan('hr:reports')->expectsOutput('2 report notices sent.')->assertSuccessful();
        $this->artisan('hr:reports')->expectsOutput('0 report notices sent.')->assertSuccessful();

        // Sami is on the schedule but does not look after HR, so is not told.
        $this->assertSame(0, $this->person->notifications()->count());
        $notices = $this->hr->notifications()->get()->keyBy(fn ($notice) => $notice->data['title']);
        $this->assertCount(2, $notices);
        $this->assertSame(HrNotice::REPORT_READY, $notices['Monthly headcount report is ready']->data['kind']);
        $this->assertSame('For March 2027.', $notices['Monthly headcount report is ready']->data['body']);
        $this->assertSame(route('hr.reports.index', ['as_at' => '2027-03-31']).'#headcount', $notices['Monthly headcount report is ready']->data['url']);
        $this->assertSame(route('hr.reports.index', ['as_at' => '2027-04-14']).'#documents', $notices['Expiring documents report is ready']->data['url']);
        $this->assertSame(['database'], (new HrNotice(HrNotice::REPORT_READY, 't', 'b', 'u'))->via($this->hr));
        $this->assertSame('2027-04-14', $monthly->fresh()->last_sent_on->toDateString());
        $this->actingAsStaff($this->hr)->get($notices['Monthly headcount report is ready']->data['url'])->assertOk()->assertSee('31 Mar 2027');

        // Friday of the same week: nothing. The Monday after: the weekly one only. Saturday 1 May is a new month and a
        // week the weekly one has not gone out in yet, so both are sent.
        $this->travelTo(CarbonImmutable::parse('2027-04-16 06:00:00', 'UTC'));
        $this->artisan('hr:reports')->expectsOutput('0 report notices sent.');
        $this->travelTo(CarbonImmutable::parse('2027-04-19 06:00:00', 'UTC'));
        $this->artisan('hr:reports')->expectsOutput('1 report notice sent.');
        $this->assertSame('2027-04-19', $weekly->fresh()->last_sent_on->toDateString());
        $this->assertSame('2027-04-14', $monthly->fresh()->last_sent_on->toDateString());
        $this->travelTo(CarbonImmutable::parse('2027-05-01 06:00:00', 'UTC'));
        $this->artisan('hr:reports')->expectsOutput('2 report notices sent.');
        $this->assertSame(5, $this->hr->notifications()->count());
        $this->assertSame('For April 2027.', $this->hr->notifications()->get()->firstWhere(fn ($notice) => str_contains($notice->data['url'], '2027-04-30'))->data['body']);
    }
}
