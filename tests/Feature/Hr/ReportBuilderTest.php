<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\LeaveStatus;
use App\Hr\LeaveType;
use App\Hr\Reports\Builder\Audience;
use App\Hr\Reports\Builder\Catalogue;
use App\Hr\Reports\Builder\ReportDefinition;
use App\Hr\Reports\Builder\ReportRunner;
use App\Hr\Reports\Builder\ScheduledReports;
use App\Models\AuditLog;
use App\Models\EmployeeDocument;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrReportFile;
use App\Models\HrSavedReport;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * Building, saving, sharing, downloading and scheduling reports on the Reports page, and its Dashboard tab.
 */
class ReportBuilderTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $other;

    private HrCompany $company;

    /** @var list<User> */
    private array $staff = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Monday 12 April 2027.
        $this->travelTo(CarbonImmutable::parse('2027-04-12 06:00:00', 'UTC'));
        Storage::fake(HrReportFile::DISK);

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->other = User::factory()->role(Role::HumanResources)->create(['name' => 'Omar Other HR']);
        $this->company = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);

        foreach (['Sami Staff' => 'Sales executive', 'Rana Staff' => '=HYPERLINK("http://x.test","click")', 'Tom Staff' => '+971 sales'] as $name => $designation) {
            $person = User::factory()->role(Role::Employee)->create(['name' => $name]);
            EmployeeProfile::factory()->create(['user_id' => $person->id, 'company_id' => $this->company->id, 'joined_on' => '2026-02-03', 'designation' => $designation]);
            $this->staff[] = $person;
        }

        LeaveRequest::factory()->create(['user_id' => $this->staff[0]->id, 'type' => LeaveType::Annual, 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-03', 'days' => 3, 'status' => LeaveStatus::Approved]);
        LeaveRequest::factory()->create(['user_id' => $this->staff[1]->id, 'type' => LeaveType::Annual, 'starts_on' => '2027-03-08', 'ends_on' => '2027-03-08', 'days' => 1, 'status' => LeaveStatus::Approved]);
        LeaveRequest::factory()->create(['user_id' => $this->staff[1]->id, 'type' => LeaveType::Sick, 'starts_on' => '2027-04-01', 'ends_on' => '2027-04-02', 'days' => 2, 'status' => LeaveStatus::Approved]);
        EmployeeDocument::factory()->create(['user_id' => $this->staff[0]->id, 'expires_on' => '2027-04-30']);
    }

    /** @return array<string, mixed> */
    private function leaveByKind(): array
    {
        return ['dataset' => 'leave_requests', 'columns' => ['name', 'leave_type', 'days'], 'group_by' => 'leave_type', 'aggregate' => 'sum', 'aggregate_column' => 'days', 'sort' => '_value', 'direction' => 'desc'];
    }

    public function test_hr_builds_a_report_groups_it_and_saves_edits_copies_and_deletes_it(): void
    {
        $this->actingAsStaff($this->hr)->get(route('hr.reports.custom.index'))->assertOk()
            ->assertSee('Build a report')->assertSee('Leave balances')->assertSee('Hiring requisitions');
        $this->actingAsStaff($this->hr)->get(route('hr.reports.custom.create', ['dataset' => 'leave_requests']))->assertOk()
            ->assertSee('Kind of leave')->assertSee('Group rows by');

        $page = $this->actingAsStaff($this->hr)->get(route('hr.reports.custom.preview', $this->leaveByKind()))->assertOk();
        $page->assertSeeInOrder(['Annual leave', '2', '4', 'Sick leave', '1', '2'])->assertSee('Sum of days')->assertSee('Save this report');

        $by = ['dataset' => 'leave_requests', 'columns' => ['name'], 'group_by' => 'starts_on'];
        $this->actingAsStaff($this->hr)->get(route('hr.reports.custom.preview', $by))->assertOk()->assertSeeInOrder(['Mar 2027', '2', 'Apr 2027', '1']);

        $this->actingAsStaff($this->hr)->post(route('hr.reports.custom.store'), $this->leaveByKind())->assertSessionHasErrors('name');
        $this->actingAsStaff($this->hr)->post(route('hr.reports.custom.store'), $this->leaveByKind() + ['name' => 'Leave by kind', 'shared' => '1'])->assertRedirect();
        $report = HrSavedReport::query()->sole();
        $this->assertSame(['leave_requests', 'leave_type', 'sum', true], [$report->dataset, $report->definition['group_by'], $report->definition['aggregate'], $report->shared]);

        $this->actingAsStaff($this->hr)->get(route('hr.reports.custom.show', $report))->assertOk()->assertSee('Leave by kind')->assertSee('Pin to my dashboard');
        $this->actingAsStaff($this->hr)->get(route('hr.reports.custom.edit', $report))->assertOk()->assertSee('value="Leave by kind"', false);
        $this->actingAsStaff($this->hr)->put(route('hr.reports.custom.update', $report), ['name' => 'Leave rows', 'shared' => '1', 'dataset' => 'leave_requests', 'columns' => ['name', 'days'], 'status' => 'approved'])
            ->assertRedirect(route('hr.reports.custom.show', $report));
        $this->assertSame(['Leave rows', null, 'approved'], [$report->fresh()->name, $report->fresh()->definition['group_by'], $report->fresh()->definition['status']]);

        $this->actingAsStaff($this->other)->post(route('hr.reports.custom.duplicate', $report))->assertRedirect();
        $copy = HrSavedReport::query()->where('owner_id', $this->other->id)->sole();
        $this->assertSame(['Copy of Leave rows', false], [$copy->name, $copy->shared]);

        $this->actingAsStaff($this->hr)->delete(route('hr.reports.custom.destroy', $report))->assertRedirect(route('hr.reports.custom.index'));
        $this->assertModelMissing($report);
        $this->assertSame(['hr_saved_report_changed', 'hr_saved_report_created', 'hr_saved_report_created', 'hr_saved_report_deleted'], AuditLog::query()->where('entity_type', 'hr_saved_report')->orderBy('action')->pluck('action')->all());
    }

    public function test_a_report_downloads_as_a_real_workbook_with_bold_headings_dates_numbers_and_formulas_kept_as_text(): void
    {
        $query = ['format' => 'xlsx', 'dataset' => 'people', 'columns' => ['name', 'designation', 'joined_on', 'years_of_service'], 'sort' => 'name'];
        $response = $this->actingAsStaff($this->hr)->get(route('hr.reports.custom.preview.download', $query))->assertOk();
        $this->assertStringContainsString('attachment; filename=people-2027-04-12.xlsx', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', (string) $response->headers->get('Content-Type'));

        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $response->streamedContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $styles = (string) $zip->getFromName('xl/styles.xml');
        $workbook = (string) $zip->getFromName('xl/workbook.xml');
        $zip->close();
        unlink($path);

        $this->assertStringContainsString('name="People"', $workbook);
        $this->assertMatchesRegularExpression('/<col [^>]*customWidth="(1|true)"/', $sheet);
        $this->assertStringContainsString('<b/>', $styles);
        $this->assertMatchesRegularExpression('/<c r="A1"[^>]* s="(\d+)"[^>]*t="inlineStr"><is><t>Name<\/t>/', $sheet);
        // The formula is a text cell: no <f> element anywhere, the text kept as it was typed.
        $this->assertStringNotContainsString('<f>', $sheet);
        $this->assertStringContainsString('<t>=HYPERLINK(&quot;http://x.test&quot;,&quot;click&quot;)</t>', $sheet);
        $this->assertStringContainsString('<t>+971 sales</t>', $sheet);
        // Joined on 3 Feb 2026 is the date serial 46056 in a date style; years of service is a number. Sami is row 5.
        $this->assertMatchesRegularExpression('/<c r="C5" s="[1-9]\d*"><v>46056<\/v><\/c><c r="D5" s="\d+"><v>1\.2<\/v><\/c>/', $sheet);
        $this->assertMatchesRegularExpression('/numFmt [^>]*formatCode="yyyy-mm-dd"/', $styles);

        $csv = $this->actingAsStaff($this->hr)->get(route('hr.reports.custom.preview.download', ['format' => 'csv'] + $query))->assertOk();
        $this->assertStringContainsString('filename=people-2027-04-12.csv', (string) $csv->headers->get('Content-Disposition'));
        $content = $csv->streamedContent();
        $this->assertStringStartsWith("\u{FEFF}Name,Designation,\"Joined on\",\"Years of service\"", $content);
        $this->assertStringContainsString("\"'=HYPERLINK(\"\"http://x.test\"\",\"\"click\"\")\"", $content);
        $this->assertStringContainsString("'+971 sales", $content);
        $this->assertStringContainsString('"Sami Staff","Sales executive",2026-02-03,1.2', $content);
    }

    public function test_download_addresses_never_end_in_a_file_extension(): void
    {
        $report = HrSavedReport::factory()->ownedBy($this->hr)->create();
        $file = HrReportFile::factory()->create(['owner_id' => $this->hr->id, 'saved_report_id' => $report->id]);

        foreach ([
            route('hr.reports.custom.preview.download', ['format' => 'xlsx', 'dataset' => 'people']),
            route('hr.reports.custom.download', ['hrSavedReport' => $report, 'format' => 'csv']),
            route('hr.reports.figures.download', ['format' => 'xlsx']),
            route('hr.reports.master.download', ['format' => 'xlsx']),
            route('hr.reports.files.download', $file),
        ] as $url) {
            $this->assertDoesNotMatchRegularExpression('/\.[a-z]{2,4}(\?|$)/i', $url);
        }
    }

    public function test_rows_stop_at_the_cap_with_a_message(): void
    {
        $audience = Audience::for($this->hr);
        $definition = ReportDefinition::parse(['dataset' => 'people', 'columns' => ['name']], app(Catalogue::class), $audience);
        $result = app(ReportRunner::class)->capAt(2)->export($definition, $audience);

        $this->assertCount(2, iterator_to_array($result->rows, false));
        $this->assertTrue($result->truncated);
        $this->assertContains('Only the first 2 rows are included. Narrow the filters to get the rest.', $result->notes);
        $this->assertSame(50000, ReportRunner::MAX_ROWS);
    }

    public function test_the_ready_made_figures_and_the_employee_master_download_as_workbooks(): void
    {
        $figures = $this->actingAsStaff($this->hr)->get(route('hr.reports.figures.download', ['format' => 'xlsx']))->assertOk();
        $this->assertStringContainsString('filename=hr-figures-2027-04-12.xlsx', (string) $figures->headers->get('Content-Disposition'));
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $figures->streamedContent());
        $zip = new ZipArchive;
        $zip->open($path);
        $workbook = (string) $zip->getFromName('xl/workbook.xml');
        $zip->close();
        unlink($path);
        $this->assertStringContainsString('name="Headcount by month"', $workbook);
        $this->assertStringContainsString('name="By company"', $workbook);
        $this->assertStringContainsString('name="Leave taken 2027"', $workbook);

        $csv = $this->actingAsStaff($this->hr)->get(route('hr.reports.figures.download', ['format' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString('"Headcount by month"', $csv);
        $this->assertStringContainsString('"Annual leave",4', $csv);

        $master = $this->actingAsStaff($this->hr)->get(route('hr.reports.master.download', ['format' => 'xlsx']))->assertOk();
        $this->assertStringContainsString('employee-master-2027-04-12.xlsx', (string) $master->headers->get('Content-Disposition'));
        $this->actingAsStaff($this->staff[0])->get(route('hr.reports.figures.download', ['format' => 'xlsx']))->assertForbidden();

        $this->actingAsStaff($this->hr)->get(route('hr.reports.index'))->assertOk()
            ->assertSee('Dashboard')->assertSee('My reports')->assertSee('Download these figures as Excel');
    }

    public function test_a_scheduled_report_leaves_a_file_for_its_owner_and_a_notice_with_a_link_never_the_data(): void
    {
        $report = HrSavedReport::factory()->ownedBy($this->hr)->defined(['dataset' => 'people', 'columns' => ['name', 'designation']])->create(['name' => 'Staff list']);

        $this->actingAsStaff($this->other)->post(route('hr.reports.custom.schedule', $report), ['frequency' => 'weekly', 'weekday' => 1])->assertForbidden();
        $this->actingAsStaff($this->hr)->post(route('hr.reports.custom.schedule', $report), ['frequency' => 'monthly', 'month_day' => 29])->assertSessionHasErrors('month_day');
        $this->actingAsStaff($this->hr)->post(route('hr.reports.custom.schedule', $report), ['frequency' => 'weekly', 'weekday' => 1, 'format' => 'csv'])
            ->assertSessionHas('hr_status', 'Scheduled: every monday. You will find the file in your bell.');
        $this->assertSame(['weekly', 1, 'csv', '2027-04-12'], [$report->fresh()->schedule_frequency, $report->fresh()->schedule_day, $report->fresh()->schedule_format, $report->fresh()->schedule_since->toDateString()]);

        $this->artisan('hr:saved-reports')->expectsOutput('1 report file made, 0 old files deleted.')->assertSuccessful();
        $this->artisan('hr:saved-reports')->expectsOutput('0 report files made, 0 old files deleted.')->assertSuccessful();

        $file = HrReportFile::query()->sole();
        $this->assertSame([$this->hr->id, 'csv', false], [$file->owner_id, $file->format, $file->truncated]);
        Storage::disk(HrReportFile::DISK)->assertExists($file->path);
        $this->assertStringContainsString("'=HYPERLINK", (string) Storage::disk(HrReportFile::DISK)->get($file->path));

        $notice = $this->hr->notifications()->sole();
        $this->assertSame(HrNotice::REPORT_READY, $notice->data['kind']);
        $this->assertSame('Your report "Staff list" is ready', $notice->data['title']);
        $this->assertSame(route('hr.reports.files.download', $file), $notice->data['url']);
        $this->assertStringNotContainsString('Sami', $notice->data['body']);
        $this->assertStringStartsWith('5 rows as CSV.', $notice->data['body']);

        $download = $this->actingAsStaff($this->hr)->get($notice->data['url'])->assertOk();
        $this->assertStringContainsString('staff-list-2027-04-12.csv', (string) $download->headers->get('Content-Disposition'));
        $this->actingAsStaff($this->other)->get($notice->data['url'])->assertForbidden();
        $this->actingAsStaff($this->hr)->get(route('hr.reports.custom.index'))->assertSee('Files from scheduled reports')->assertSee('Download CSV');

        // The Monday after it runs again; once a file passes its keeping time it is deleted and its link gives 404.
        $this->travelTo(CarbonImmutable::parse('2027-04-19 06:00:00', 'UTC'));
        $this->assertTrue(app(ScheduledReports::class)->isDue($report->fresh(), CarbonImmutable::parse('2027-04-19', 'UTC')));
        $this->travelTo(CarbonImmutable::parse('2027-04-27 06:00:00', 'UTC'));
        $this->actingAsStaff($this->hr)->get($notice->data['url'])->assertNotFound();
        $this->artisan('hr:saved-reports')->expectsOutput('1 report file made, 1 old file deleted.');
        Storage::disk(HrReportFile::DISK)->assertMissing($file->path);

        // Someone who can no longer run reports gets nothing.
        $this->hr->forceFill(['is_active' => false])->save();
        $this->travelTo(CarbonImmutable::parse('2027-05-03 06:00:00', 'UTC'));
        $this->artisan('hr:saved-reports')->expectsOutput('0 report files made, 0 old files deleted.');
    }

    public function test_a_monthly_schedule_falls_on_its_day_and_a_missed_day_is_caught_up_once(): void
    {
        $runs = app(ScheduledReports::class);
        $report = HrSavedReport::factory()->ownedBy($this->hr)->monthlyOn(10, since: '2027-04-01')->make();

        $this->assertTrue($runs->isDue($report, CarbonImmutable::parse('2027-04-12', 'UTC')));
        $report->last_run_on = CarbonImmutable::parse('2027-04-12', 'UTC');
        $this->assertFalse($runs->isDue($report, CarbonImmutable::parse('2027-05-09', 'UTC')));
        $this->assertTrue($runs->isDue($report, CarbonImmutable::parse('2027-05-10', 'UTC')));
        $this->assertSame('Every month on the 10th', $report->scheduleLabel());
        $this->assertFalse($runs->isDue(HrSavedReport::factory()->monthlyOn(1, since: '2027-04-12')->make(), CarbonImmutable::parse('2027-04-12', 'UTC')));
    }

    public function test_saved_reports_run_every_morning(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => str_contains((string) $event->command, 'hr:saved-reports'));

        $this->assertCount(1, $events);
        $this->assertSame('40 7 * * *', $events->first()->expression);
        $this->assertSame('Asia/Dubai', (string) $events->first()->timezone);
    }

    public function test_the_dashboard_shows_tiles_charts_and_pinned_reports_without_inline_styles(): void
    {
        $report = HrSavedReport::factory()->ownedBy($this->hr)->defined($this->leaveByKind())->create(['name' => 'Leave by kind']);
        $this->actingAsStaff($this->hr)->post(route('hr.reports.custom.pin', $report), ['pinned' => 1])->assertSessionHas('hr_status', 'Pinned to your dashboard.');

        $listing = HrSavedReport::factory()->ownedBy($this->hr)->create();
        $this->actingAsStaff($this->hr)->post(route('hr.reports.custom.pin', $listing), ['pinned' => 1])->assertSessionHas('hr_error');

        $page = $this->actingAsStaff($this->hr)->get(route('hr.reports.dashboard'))->assertOk();
        $page->assertSee('Employed')->assertSee('Absence rate, last 30 days')->assertSee('Documents expiring in 30 days')
            ->assertSee('Open requisitions')->assertSee('Headcount by country')->assertSee('Joiners and leavers by month')
            ->assertSee('Pinned reports')->assertSee('Leave by kind')->assertSee('Sum of days')
            ->assertSee('<svg class="hr-chart"', false)->assertSee('hr-reports.css');
        $main = substr((string) $page->getContent(), (int) strpos((string) $page->getContent(), '<h1>Reports</h1>'));
        $main = substr($main, 0, (int) strpos($main, '</main>'));
        $this->assertStringContainsString('Pinned reports', $main);
        $this->assertStringNotContainsString(' style="', $main);
        $this->assertStringNotContainsString('<script', $main);

        // A manager sees their own team's tiles.
        $manager = User::factory()->role(Role::Employee)->create(['name' => 'Mona Manager']);
        $this->staff[0]->forceFill(['reports_to_id' => $manager->id])->save();
        $this->actingAsStaff($manager)->get(route('hr.reports.dashboard'))->assertOk()
            ->assertSee('The figures cover the people who report to you.')->assertSee('Away in the next 30 days')->assertDontSee('Open requisitions');
    }
}
