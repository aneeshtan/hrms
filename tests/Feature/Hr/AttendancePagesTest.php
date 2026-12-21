<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Attendance\AttendanceSettings;
use App\Models\EmployeeProfile;
use App\Models\HrAttendanceDay;
use App\Models\HrAttendanceImport;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** The Attendance page for staff, managers and HR; settings; the payroll download; the daily digest. */
class AttendancePagesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $manager;

    private User $report;

    private User $outsider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-16 06:00:00', 'UTC'));
        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->manager = User::factory()->role(Role::Employee)->create(['name' => 'Mona Manager']);
        $this->report = User::factory()->role(Role::Employee)->reportsTo($this->manager)->create(['name' => 'Rami Report']);
        $this->outsider = User::factory()->role(Role::Employee)->create(['name' => 'Olga Outsider']);
        EmployeeProfile::factory()->create(['user_id' => $this->report->id, 'scanner_user_id' => '220']);
        EmployeeProfile::factory()->create(['user_id' => $this->outsider->id, 'scanner_user_id' => '382']);
    }

    public function test_staff_see_their_own_month_only(): void
    {
        $this->actingAsStaff($this->outsider)->get(route('hr.attendance.index'))->assertOk()
            ->assertSee('My month: December 2026')
            ->assertSee('Attendance')
            ->assertDontSee('Upload scanner files')
            ->assertDontSee('My team on')
            ->assertDontSee('Rami Report');

        $this->actingAsStaff($this->outsider)->get(route('hr.attendance.download'))->assertForbidden();
        $this->actingAsStaff($this->outsider)->put(route('hr.attendance.settings'), ['hours' => ['default' => ['start' => '08:00', 'end' => '17:00']]])->assertForbidden();
        $this->actingAsStaff($this->outsider)->get(route('hr.index'))->assertOk()->assertSee(route('hr.attendance.index'), false);
    }

    public function test_a_manager_sees_their_team_only_on_the_board_the_month_and_the_download(): void
    {
        $this->importSample();

        $this->actingAsStaff($this->manager)->get(route('hr.attendance.index', ['date' => '2026-12-15']))->assertOk()
            ->assertSee('My team on Tuesday 15 Dec 2026')
            ->assertSee('Rami Report')
            ->assertSee('Absent, not explained')
            ->assertDontSee('Olga Outsider')
            ->assertDontSee('Upload scanner files');

        $this->actingAsStaff($this->manager)->get(route('hr.attendance.index', ['date' => '2026-12-15', 'status' => 'present']))->assertOk()
            ->assertSee('Nobody matches.');

        $csv = $this->actingAsStaff($this->manager)->get(route('hr.attendance.download', ['month' => '2026-12']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Rami Report', $csv);
        $this->assertStringNotContainsString('Olga Outsider', $csv);
        $this->assertStringContainsString('"Working days","Present days","Unexplained absence days"', $csv);
    }

    public function test_hr_sees_everyone_uploads_and_downloads_the_month(): void
    {
        $this->importSample();

        $this->actingAsStaff($this->hr)->get(route('hr.attendance.index', ['date' => '2026-12-15']))->assertOk()
            ->assertSee('Upload scanner files')
            ->assertSee('Everyone on Tuesday 15 Dec 2026')
            ->assertSee('Rami Report')
            ->assertSee('Olga Outsider')
            ->assertSee('Scanner IDs not linked (20)')
            ->assertSee('Office hours and overtime');

        $response = $this->actingAsStaff($this->hr)->get(route('hr.attendance.download', ['month' => '2026-12']))->assertOk();
        $this->assertStringContainsString('attendance-2026-12.csv', (string) $response->headers->get('Content-Disposition'));
        $lines = array_values(array_filter(explode("\n", $response->streamedContent())));
        $rami = collect($lines)->first(fn (string $line): bool => str_starts_with($line, '"Rami Report"'));
        $this->assertNotNull($rami);
        $cells = str_getcsv($rami, ',', '"', '');
        $this->assertSame('220', $cells[2]);
        $this->assertSame('1', $cells[7]);
        $this->assertSame('A', $cells[11 + 14]);
    }

    public function test_the_month_table_marks_each_day_and_counts_beside_the_name(): void
    {
        HrAttendanceDay::factory()->absent()->create(['user_id' => $this->report->id, 'scanner_user_id' => '220', 'work_date' => '2026-12-15']);

        $this->actingAsStaff($this->manager)->get(route('hr.attendance.index', ['month' => '2026-12']))->assertOk()
            ->assertSee('title="Tue 15 Dec: Absent, not explained"', false)
            ->assertSee('<span class="hr-att is-absent">A</span>', false)
            ->assertSeeInOrder(['Person', 'Present', 'Absent', 'Late', 'Working days', 'Rami Report'])
            ->assertDontSee('Back to this month')
            // Weekends still to come are already known as days off, and do not count as working days.
            ->assertSee('title="Sat 26 Dec: Weekend or holiday"', false)
            ->assertSee('title="Mon 28 Dec: Still to come"', false)
            ->assertSee('<td class="hr-att-sum is-first">23</td>', false)
            ->assertDontSee('Sat 26 Dec</td>', false);
        $this->actingAsStaff($this->manager)->get(route('hr.attendance.index', ['month' => '2026-11']))->assertOk()->assertSee('Back to this month');
        $this->actingAsStaff($this->hr)->get(route('hr.attendance.index', ['company' => 999]))->assertOk()->assertSee('Nobody matches.');
    }

    public function test_the_download_keeps_names_from_running_as_spreadsheet_formulas(): void
    {
        $this->report->update(['name' => '=HYPERLINK("http://evil.example","x")']);

        $csv = $this->actingAsStaff($this->hr)->get(route('hr.attendance.download', ['month' => '2026-12']))->assertOk()->streamedContent();

        $this->assertStringStartsWith("\u{FEFF}", $csv);
        $this->assertStringNotContainsString("\n\"=HYPERLINK", $csv);
        $this->assertStringContainsString("\"'=HYPERLINK(", $csv);
    }

    public function test_hr_saves_office_hours_and_a_wrong_line_is_refused(): void
    {
        $this->actingAsStaff($this->hr)->put(route('hr.attendance.settings'), [
            'hours' => ['default' => ['start' => '18:00', 'end' => '09:00', 'grace' => 10]],
        ])->assertSessionHas('hr_error', 'The office closes after it opens: choose an end time after the start time.');

        $this->actingAsStaff($this->hr)->put(route('hr.attendance.settings'), [
            'count_lateness' => '1',
            'hours' => ['default' => ['start' => '08:30', 'end' => '17:30', 'grace' => 10, 'overtime_types' => ['labour', 'employee'], 'overtime_grades' => 'A']],
        ])->assertRedirect(route('hr.attendance.index').'#settings')->assertSessionHas('hr_status');

        $hours = app(AttendanceSettings::class)->hoursFor(null);
        $this->assertSame('08:30', $hours['start']);
        $this->assertSame(10, $hours['grace']);
        $this->assertSame(['employee', 'labour'], $hours['overtime_types']);
        $this->assertSame(['A'], $hours['overtime_grades']);
        $this->assertSame('dmy', app(AttendanceSettings::class)->scannerDateOrder());

        $this->actingAsStaff($this->hr)->put(route('hr.attendance.settings'), [
            'scanner_date_order' => 'mdy',
            'hours' => ['default' => ['start' => '08:30', 'end' => '17:30', 'grace' => 10, 'overtime_types' => ['labour', 'employee'], 'overtime_grades' => 'A']],
        ])->assertSessionHas('hr_status');
        $this->assertSame('mdy', app(AttendanceSettings::class)->scannerDateOrder());
        $this->actingAsStaff($this->hr)->get(route('hr.attendance.index'))->assertSee('Scanner date order');
        $this->actingAsStaff($this->outsider)->get(route('hr.attendance.index'))->assertSee('08:30 to 17:30, with 10 minutes');
    }

    public function test_the_first_import_with_yesterdays_data_sends_the_digest_once(): void
    {
        $this->importSample();

        $hrBell = $this->hr->unreadNotifications()->sole();
        $this->assertSame(HrNotice::ATTENDANCE_DIGEST, $hrBell->data['kind']);
        $this->assertSame('Attendance for Tuesday 15 Dec (everyone)', $hrBell->data['title']);
        $this->assertSame('2 absences not explained, 0 late arrivals and 0 missing punch-outs.', $hrBell->data['body']);
        $managerBell = $this->manager->unreadNotifications()->sole();
        $this->assertSame('Attendance for Tuesday 15 Dec (your team)', $managerBell->data['title']);
        $this->assertSame(0, $this->outsider->notifications()->count());
        $this->assertSame('2026-12-15', HrAttendanceImport::query()->sole()->digest_for->toDateString());

        $this->importSample();
        $this->artisan('hr:attendance-digest')->expectsOutputToContain('No digest sent')->assertSuccessful();
        $this->assertSame(1, $this->hr->notifications()->count());
        $this->assertSame(1, $this->manager->notifications()->count());
    }

    public function test_the_command_sends_the_digest_when_no_import_did(): void
    {
        HrAttendanceDay::factory()->absent()->create(['user_id' => $this->report->id, 'scanner_user_id' => '220', 'work_date' => '2026-12-15']);
        HrAttendanceImport::factory()->create();

        $this->artisan('hr:attendance-digest')->expectsOutputToContain('Attendance digest sent to 2 people')->assertSuccessful();
        $this->assertSame('1 absence not explained, 0 late arrivals and 0 missing punch-outs.', $this->manager->unreadNotifications()->sole()->data['body']);
        $this->artisan('hr:attendance-digest')->expectsOutputToContain('No digest sent')->assertSuccessful();
    }

    private function importSample(): void
    {
        $this->actingAsStaff($this->hr)->post(route('hr.attendance.imports.store'), [
            'files' => [UploadedFile::fake()->createWithContent('daily.csv', AttendanceImportTest::SAMPLE)],
        ])->assertSessionHas('hr_status');
    }
}
