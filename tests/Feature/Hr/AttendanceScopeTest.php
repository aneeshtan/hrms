<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Attendance\AttendanceBook;
use App\Hr\Attendance\AttendanceSettings;
use App\Hr\Attendance\DayStatus;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrAttendanceDay;
use App\Models\HrAttendanceExplanation;
use App\Models\HrAttendanceImport;
use App\Models\HrCompany;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Attendance in a group of several companies and countries: HR of a country see, link, decide and set the hours of
 * their own people and companies; a country manager reads theirs; the group-wide parts stay with HR of the whole
 * group; the page shows one company and fifty people at a time; the digest counts each HR person's own people.
 */
class AttendanceScopeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $oman;

    private User $groupHr;

    private User $gulfHr;

    private User $omanViewer;

    private User $inGulf;

    private User $inOman;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 16 December 2026, 10:00 in Dubai.
        $this->travelTo(CarbonImmutable::parse('2026-12-16 06:00:00', 'UTC'));

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);

        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        $this->gulfHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Aisha Gulf']);
        HrAccessGrant::factory()->holder($this->gulfHr)->country('AE')->create();
        $this->omanViewer = User::factory()->role(Role::Manager)->create(['name' => 'Victor Viewer']);
        HrAccessGrant::factory()->holder($this->omanViewer)->country('OM')->viewer()->create();

        $this->inGulf = $this->staffIn($this->gulf, 'Sami Gulf', '220');
        $this->inOman = $this->staffIn($this->oman, 'Omar Oman', '382');
    }

    private function staffIn(HrCompany $company, string $name, ?string $scannerId = null): User
    {
        $user = User::factory()->role(Role::Employee)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'scanner_user_id' => $scannerId]);

        return $user;
    }

    public function test_hr_and_viewers_see_only_their_people_and_group_hr_starts_on_one_company(): void
    {
        $this->actingAsStaff($this->gulfHr)->get(route('hr.attendance.index'))->assertOk()
            ->assertSee('Sami Gulf')
            ->assertDontSee('Omar Oman')
            ->assertSee('Office hours and overtime')
            ->assertDontSee('Upload scanner files')
            ->assertDontSee('Start door attendance');
        $this->actingAsStaff($this->gulfHr)->get(route('hr.attendance.index', ['company' => $this->oman->id]))->assertOk()->assertSee('Nobody matches.');

        $this->actingAsStaff($this->omanViewer)->get(route('hr.attendance.index'))->assertOk()
            ->assertSee('Omar Oman')
            ->assertDontSee('Sami Gulf')
            ->assertDontSee('Office hours and overtime')
            ->assertDontSee('Scanner IDs not linked');
        $csv = $this->actingAsStaff($this->omanViewer)->get(route('hr.attendance.download', ['month' => '2026-12']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Omar Oman', $csv);
        $this->assertStringNotContainsString('Sami Gulf', $csv);

        // HR of the whole group start on the first company, and choose all of them.
        $this->actingAsStaff($this->groupHr)->get(route('hr.attendance.index'))->assertOk()
            ->assertSee('Sami Gulf')
            ->assertDontSee('Omar Oman')
            ->assertSee('Upload scanner files');
        $this->actingAsStaff($this->groupHr)->get(route('hr.attendance.index', ['company' => 'all']))->assertOk()
            ->assertSee('Sami Gulf')
            ->assertSee('Omar Oman');
    }

    public function test_the_board_shows_fifty_people_a_page_and_searches_by_name(): void
    {
        foreach (range(1, 52) as $n) {
            $this->staffIn($this->gulf, sprintf('SAMPLE Person %02d', $n));
        }

        $this->actingAsStaff($this->gulfHr)->get(route('hr.attendance.index'))->assertOk()
            ->assertSee('Page 1 of 2, 53 people in all')
            ->assertSee('SAMPLE Person 01')
            ->assertDontSee('Sami Gulf');
        $this->actingAsStaff($this->gulfHr)->get(route('hr.attendance.index', ['page' => 2]))->assertOk()->assertSee('Sami Gulf');
        $this->actingAsStaff($this->gulfHr)->get(route('hr.attendance.index', ['q' => 'Sami']))->assertOk()
            ->assertSee('Sami Gulf')
            ->assertDontSee('SAMPLE Person 01');
    }

    public function test_explanations_and_overtime_are_decided_by_the_persons_hr_and_never_a_viewer(): void
    {
        $gulfExplanation = HrAttendanceExplanation::factory()->create(['user_id' => $this->inGulf->id]);
        $omanExplanation = HrAttendanceExplanation::factory()->create(['user_id' => $this->inOman->id]);
        $decide = fn (User $actor, HrAttendanceExplanation $explanation) => $this->actingAsStaff($actor)
            ->put(route('hr.attendance.explanations.decide', $explanation), ['decision' => 'accept']);

        $this->actingAsStaff($this->gulfHr)->get(route('hr.attendance.index'))->assertOk()->assertSee('Explanations waiting (1)');
        $decide($this->gulfHr, $omanExplanation)->assertForbidden();
        $decide($this->omanViewer, $omanExplanation)->assertForbidden();
        $decide($this->gulfHr, $gulfExplanation)->assertSessionHas('hr_status');
        $decide($this->groupHr, $omanExplanation)->assertSessionHas('hr_status');

        $day = HrAttendanceDay::factory()->create(['user_id' => $this->inOman->id, 'scanner_user_id' => '382', 'work_date' => '2026-12-14', 'overtime_minutes' => 60]);
        $this->actingAsStaff($this->gulfHr)->put(route('hr.attendance.overtime.decide', $day), ['approved_minutes' => 60])->assertForbidden();
        $this->assertNull($day->fresh()->overtime_decided_at);
    }

    public function test_scanner_ids_are_linked_to_hrs_own_people_and_the_group_wide_parts_stay_with_group_hr(): void
    {
        $this->actingAsStaff($this->gulfHr)->put(route('hr.attendance.scanner-id.update', $this->inOman), ['scanner_user_id' => '999'])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.attendance.links.store'), ['links' => ['777' => $this->inOman->id]])->assertForbidden();
        $this->assertSame('382', $this->inOman->employeeProfile()->value('scanner_user_id'));
        $this->actingAsStaff($this->gulfHr)->put(route('hr.attendance.scanner-id.update', $this->inGulf), ['scanner_user_id' => '221'])->assertSessionHas('hr_status');

        $this->actingAsStaff($this->gulfHr)->post(route('hr.attendance.imports.store'), [
            'files' => [UploadedFile::fake()->createWithContent('daily.csv', AttendanceImportTest::SAMPLE)],
        ])->assertForbidden();
        $this->assertSame(0, HrAttendanceImport::query()->count());
        $this->actingAsStaff($this->gulfHr)->put(route('hr.attendance.start'), ['stop' => 1])->assertForbidden();
    }

    public function test_country_hr_set_the_hours_of_their_companies_only(): void
    {
        $this->actingAsStaff($this->groupHr)->put(route('hr.attendance.settings'), [
            'count_lateness' => '1',
            'hours' => [
                'default' => ['start' => '09:00', 'end' => '18:00', 'grace' => 15, 'overtime_types' => ['labour']],
                $this->oman->id => ['start' => '07:00', 'end' => '15:00', 'grace' => 5],
            ],
        ])->assertSessionHas('hr_status');

        $this->actingAsStaff($this->gulfHr)->put(route('hr.attendance.settings'), [
            'hours' => [$this->oman->id => ['start' => '10:00', 'end' => '19:00']],
        ])->assertForbidden();

        $this->actingAsStaff($this->gulfHr)->put(route('hr.attendance.settings'), [
            'scanner_date_order' => 'mdy',
            'hours' => [
                'default' => ['start' => '06:00', 'end' => '12:00'],
                $this->gulf->id => ['start' => '08:00', 'end' => '16:00', 'grace' => 0],
            ],
        ])->assertSessionHas('hr_status');

        $settings = app(AttendanceSettings::class);
        $this->assertSame('08:00', $settings->hoursFor($this->gulf->id)['start']);
        $this->assertSame('07:00', $settings->hoursFor($this->oman->id)['start'], 'Another country\'s line stays as saved.');
        $this->assertSame('09:00', $settings->hoursFor(null)['start'], 'The company-wide line stays with HR of the whole group.');
        $this->assertSame('dmy', $settings->scannerDateOrder());
        $this->assertTrue($settings->countsLateness());
    }

    public function test_each_hr_persons_digest_counts_their_own_people(): void
    {
        HrAttendanceDay::factory()->absent()->create(['user_id' => $this->inGulf->id, 'scanner_user_id' => '220', 'work_date' => '2026-12-15']);
        HrAttendanceDay::factory()->absent()->create(['user_id' => $this->inOman->id, 'scanner_user_id' => '382', 'work_date' => '2026-12-15']);
        HrAttendanceImport::factory()->create();

        $this->artisan('hr:attendance-digest')->assertSuccessful();

        $gulf = $this->gulfHr->unreadNotifications()->sole()->data;
        $this->assertSame('Attendance for Tuesday 15 Dec (the people you look after)', $gulf['title']);
        $this->assertSame('1 absence not explained, 0 late arrivals and 0 missing punch-outs.', $gulf['body']);
        $group = $this->groupHr->unreadNotifications()->sole()->data;
        $this->assertSame('Attendance for Tuesday 15 Dec (everyone)', $group['title']);
        $this->assertSame('2 absences not explained, 0 late arrivals and 0 missing punch-outs.', $group['body']);
        $this->assertSame(0, $this->omanViewer->notifications()->count());
    }

    public function test_a_days_status_follows_the_time_zone_of_the_persons_company(): void
    {
        // 14:00 UTC on 16 December: 18:00 in Dubai, already 04:00 on 17 December in Kiritimati (UTC+14).
        $this->travelTo(CarbonImmutable::parse('2026-12-16 14:00:00', 'UTC'));
        $this->oman->update(['timezone' => 'Pacific/Kiritimati']);
        $book = app(AttendanceBook::class);
        $thursday = CarbonImmutable::parse('2026-12-17', 'UTC');

        $this->assertSame(DayStatus::UPCOMING, $book->on($this->inGulf->fresh(), $thursday)->status);
        $this->assertNotSame(DayStatus::UPCOMING, $book->on($this->inOman->fresh(), $thursday)->status);
    }
}
