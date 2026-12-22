<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Attendance\AttendanceImports;
use App\Hr\OwnRecord;
use App\Models\AuditLog;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrAttendanceDay;
use App\Models\HrAttendanceImport;
use App\Models\HrClockPunch;
use App\Models\HrClockSite;
use App\Models\HrCompany;
use App\Models\HrRosterDay;
use App\Models\HrShift;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Clock-in from the phone: off until HR turns it on; inside the site's circle only, unless the company or the person
 * may clock in from anywhere; refused when the place is too rough, the phone's clock is off or there are too many
 * punches; the day's first In and last Out join the door scanner's; where a punch was made is seen only by the person
 * and their HR.
 */
class AttendanceClockInTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const SITE = ['latitude' => 25.204849, 'longitude' => 55.270783];

    private HrCompany $gulf;

    private HrCompany $oman;

    private User $gulfHr;

    private User $omanHr;

    private User $manager;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 16 December 2026, 10:00 in Dubai.
        $this->travelTo(CarbonImmutable::parse('2026-12-16 06:00:00', 'UTC'));
        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE', 'timezone' => 'Asia/Dubai']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);
        $this->gulfHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Aisha Gulf']);
        HrAccessGrant::factory()->holder($this->gulfHr)->country('AE')->create();
        $this->omanHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Olga Oman']);
        HrAccessGrant::factory()->holder($this->omanHr)->country('OM')->create();
        $this->manager = User::factory()->role(Role::Employee)->create(['name' => 'Mona Manager']);
        $this->person = User::factory()->role(Role::Employee)->reportsTo($this->manager)->create(['name' => 'Pat Person']);
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'company_id' => $this->gulf->id, 'scanner_user_id' => 's1', 'joined_on' => '2025-01-01']);
    }

    public function test_the_browser_may_ask_for_location_on_attendance_and_nowhere_else(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.attendance.index'))->assertOk()
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(self), payment=(), usb=()');
        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
    }

    public function test_clock_in_is_off_until_hr_turns_it_on(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.attendance.index'))->assertOk()->assertDontSee('Clock in from your phone')->assertDontSee('hr-clock.js');
        $this->punch(self::SITE)->assertStatus(422)->assertJsonPath('message', 'Clock-in from the phone is not on for your company. Use the door scanner.');
        $this->assertSame(0, HrClockPunch::query()->count());

        $this->actingAsStaff($this->omanHr)->put(route('hr.attendance.clock-sites.update', $this->gulf), ['enabled' => 1, 'radius_m' => 150] + self::SITE)->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.attendance.clock-sites.update', $this->gulf), ['enabled' => 1, 'radius_m' => 150])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->gulfHr)->put(route('hr.attendance.clock-sites.update', $this->gulf), ['enabled' => 1, 'radius_m' => 150] + self::SITE)->assertSessionHas('hr_status');

        $this->actingAsStaff($this->person)->get(route('hr.attendance.index'))->assertOk()
            ->assertSee('Clock in from your phone')
            ->assertSee('nothing is tracked in between')
            ->assertSee('hr-clock.js');
    }

    public function test_a_punch_inside_the_boundary_fills_the_day_and_the_next_one_clocks_out(): void
    {
        $this->site();

        $this->punch(self::SITE)->assertOk()->assertJsonPath('message', 'Clocked in at 10:00.')->assertJsonPath('next', 'out');
        $day = HrAttendanceDay::query()->where('user_id', $this->person->id)->firstOrFail();
        $this->assertSame(['2026-12-16', '10:00:00', null, 'mobile', 'mobile'], [$day->work_date->toDateString(), $day->first_in, $day->last_out, $day->source, $day->sources]);
        $this->assertSame('s1', $day->scanner_user_id);

        $this->travel(9)->hours();
        $this->punch(['latitude' => 25.2052, 'longitude' => 55.2711])->assertOk()->assertJsonPath('message', 'Clocked out at 19:00.');
        $day->refresh();
        $this->assertSame('19:00:00', $day->last_out);
        $this->assertSame(540, $day->total_minutes);
        $this->assertSame(0, $day->overtime_minutes, 'Nine hours against 09:00 to 18:00 is no overtime.');

        $punch = HrClockPunch::query()->latest('id')->firstOrFail();
        $this->assertSame([HrClockPunch::OUT, true, 'mobile'], [$punch->direction, $punch->inside, $punch->source]);
        $this->assertTrue(AuditLog::query()->where('action', 'hr_clock_punched')->exists());
    }

    public function test_a_punch_outside_the_boundary_or_with_a_rough_place_or_a_wrong_clock_is_refused(): void
    {
        $this->site();

        $this->punch(['latitude' => 25.214849, 'longitude' => 55.270783])->assertStatus(422)
            ->assertJsonPath('message', 'You are about 1.1 km from your site, outside its 150 m boundary. Clock in when you are there.');
        $this->punch(self::SITE, accuracy: 450)->assertStatus(422)->assertJsonFragment(['ok' => false]);
        $this->punch(self::SITE, clientTime: now()->subMinutes(20)->getTimestamp() * 1000)->assertStatus(422);
        $this->punch([])->assertStatus(422)->assertJsonPath('message', 'Your phone did not give its location. Allow location for this site and try again.');

        $this->assertSame(0, HrClockPunch::query()->count());
        $this->assertSame(3, AuditLog::query()->where('action', 'hr_clock_refused')->count());
        $this->assertStringNotContainsString('25.21', (string) json_encode(AuditLog::query()->where('action', 'hr_clock_refused')->pluck('after')));
    }

    public function test_hr_does_not_let_themselves_clock_in_from_anywhere(): void
    {
        EmployeeProfile::factory()->create(['user_id' => $this->gulfHr->id, 'company_id' => $this->gulf->id, 'joined_on' => '2025-01-01']);
        $secondGulfHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Gulf']);
        HrAccessGrant::factory()->holder($secondGulfHr)->country('AE')->create();

        $this->actingAsStaff($this->gulfHr)->put(route('hr.attendance.clock-anywhere', $this->gulfHr), ['anywhere' => 1])->assertSessionHas('hr_error', OwnRecord::REFUSED);
        $this->assertFalse((bool) $this->gulfHr->employeeProfile()->value('clock_anywhere'));

        $this->actingAsStaff($secondGulfHr)->put(route('hr.attendance.clock-anywhere', $this->gulfHr), ['anywhere' => 1])->assertSessionHas('hr_status');
        $this->assertTrue((bool) $this->gulfHr->employeeProfile()->value('clock_anywhere'));
    }

    public function test_field_staff_clock_in_from_anywhere_and_a_day_holds_at_most_six_punches(): void
    {
        $this->site();
        $this->actingAsStaff($this->omanHr)->put(route('hr.attendance.clock-anywhere', $this->person), ['anywhere' => 1])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.attendance.clock-anywhere', $this->person), ['anywhere' => 1])->assertSessionHas('hr_status');

        $this->punch(['latitude' => 24.4539, 'longitude' => 54.3773])->assertOk();
        $this->punch([])->assertOk();
        $punches = HrClockPunch::query()->orderBy('id')->get();
        $this->assertSame([false, true], [$punches[0]->inside, $punches[0]->anywhere]);
        $this->assertNull($punches[1]->latitude);

        foreach (range(1, 4) as $more) {
            $this->punch(self::SITE)->assertOk();
        }

        $this->punch(self::SITE)->assertStatus(422)->assertJsonPath('message', 'You have clocked in and out 6 times today already. Ask your manager or HR to correct the day.');
    }

    public function test_the_earliest_in_and_latest_out_of_scanner_and_phone_count_and_the_day_lists_both(): void
    {
        $this->site();
        $this->punch(self::SITE)->assertOk();

        // The scanner saw the person later in the morning and leaving at 18:10: its In does not replace the phone's.
        app(AttendanceImports::class)->import(implode("\n", [
            'Date,Name,User ID,Department,Shift,Leave,In,Out,Exception,Regular hours,Overtime hours,Total Work Hours',
            '2026/12/16,Pat Person,s1,Sales,Day,-,10:20:00,18:10:00,-,7:50:00,0:00:00,7:50:00',
        ]), 'daily.csv', HrAttendanceImport::UPLOAD, $this->gulfHr);

        $day = HrAttendanceDay::query()->where('user_id', $this->person->id)->sole();
        $this->assertSame(['10:00:00', '18:10:00'], [$day->first_in, $day->last_out]);
        $this->assertSame('mobile,scanner', $day->sources);
        $this->assertSame(470, $day->total_minutes, 'The scanner\'s own minutes are kept.');

        // A phone punch-out earlier than the scanner's does not replace it.
        $this->travelTo(CarbonImmutable::parse('2026-12-16 13:00:00', 'UTC'));
        $this->punch(self::SITE)->assertOk();
        $this->assertSame('18:10:00', $day->fresh()->last_out);
    }

    public function test_a_punch_after_midnight_on_a_night_shift_belongs_to_the_shifts_day(): void
    {
        $this->site();
        $night = HrShift::factory()->night()->create(['company_id' => $this->gulf->id, 'break_minutes' => 0]);
        HrRosterDay::factory()->create(['user_id' => $this->person->id, 'work_date' => '2026-12-16', 'published' => (string) $night->id]);
        $this->travelTo(CarbonImmutable::parse('2026-12-16 18:00:00', 'UTC'));
        $this->punch(self::SITE)->assertOk()->assertJsonPath('message', 'Clocked in at 22:00.');
        $this->travelTo(CarbonImmutable::parse('2026-12-17 02:30:00', 'UTC'));
        $this->punch(self::SITE)->assertOk()->assertJsonPath('message', 'Clocked out at 06:30.');

        $day = HrAttendanceDay::query()->where('user_id', $this->person->id)->sole();
        $this->assertSame(['2026-12-16', '22:00:00', '06:30:00'], [$day->work_date->toDateString(), $day->first_in, $day->last_out]);
        $this->assertSame([480, 30], [$day->regular_minutes, $day->overtime_minutes]);
    }

    public function test_where_a_punch_was_made_is_seen_only_by_the_person_and_their_hr(): void
    {
        $this->site();
        $this->punch(self::SITE)->assertOk();

        $this->actingAsStaff($this->person)->get(route('hr.attendance.index'))->assertOk()->assertSee('in 10:00 (0 m from the site)');
        $this->actingAsStaff($this->gulfHr)->get(route('hr.attendance.index'))->assertOk()->assertSee('Phone clock-ins on')->assertSee('25.204849, 55.270783');
        $this->actingAsStaff($this->omanHr)->get(route('hr.attendance.index'))->assertOk()->assertDontSee('25.204849');
        $this->actingAsStaff($this->manager)->get(route('hr.attendance.index'))->assertOk()->assertSee('Pat Person')->assertDontSee('25.204849');
    }

    private function site(): void
    {
        HrClockSite::factory()->create(['company_id' => $this->gulf->id] + self::SITE);
    }

    /** @param  array<string, float>  $place */
    private function punch(array $place, int $accuracy = 15, ?int $clientTime = null): TestResponse
    {
        return $this->actingAsStaff($this->person)->postJson(route('hr.attendance.clock'), $place + [
            'accuracy' => $place === [] ? null : $accuracy,
            'client_time' => $clientTime ?? now()->getTimestamp() * 1000,
        ]);
    }
}
