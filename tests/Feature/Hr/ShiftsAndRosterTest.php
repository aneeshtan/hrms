<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Attendance\AttendanceBook;
use App\Hr\Attendance\DayStatus;
use App\Hr\Shifts\ShiftDay;
use App\Hr\Shifts\ShiftFor;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrAttendanceDay;
use App\Models\HrCompany;
use App\Models\HrHoliday;
use App\Models\HrRosterDay;
use App\Models\HrRosterPattern;
use App\Models\HrShift;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Shifts and rosters: with nothing rostered a day follows the company's hours as before; a published shift decides
 * lateness, early leaving and missing punches, also across midnight; a rostered day off and a rostered weekend shift
 * change which days are worked; only HR of the person or their manager sets a roster, never their own, and publishing
 * tells the people affected.
 */
class ShiftsAndRosterTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $oman;

    private User $gulfHr;

    private User $omanHr;

    private User $manager;

    private User $person;

    private User $inOman;

    private HrShift $morning;

    private HrShift $night;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 16 December 2026, 10:00 in Dubai.
        $this->travelTo(CarbonImmutable::parse('2026-12-16 06:00:00', 'UTC'));

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE', 'work_pattern' => 'mon_fri']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);
        $this->gulfHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Aisha Gulf']);
        HrAccessGrant::factory()->holder($this->gulfHr)->country('AE')->create();
        $this->omanHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Olga Oman']);
        HrAccessGrant::factory()->holder($this->omanHr)->country('OM')->create();
        $this->manager = User::factory()->role(Role::Employee)->create(['name' => 'Mona Manager']);
        EmployeeProfile::factory()->create(['user_id' => $this->manager->id, 'company_id' => $this->gulf->id, 'joined_on' => '2025-01-01']);
        $this->person = User::factory()->role(Role::Employee)->reportsTo($this->manager)->create(['name' => 'Pat Person']);
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'company_id' => $this->gulf->id, 'scanner_user_id' => 'S1', 'joined_on' => '2025-01-01']);
        $this->inOman = User::factory()->role(Role::Employee)->create(['name' => 'Omar Oman']);
        EmployeeProfile::factory()->create(['user_id' => $this->inOman->id, 'company_id' => $this->oman->id, 'scanner_user_id' => 'S2', 'joined_on' => '2025-01-01']);

        $this->morning = HrShift::factory()->create(['company_id' => $this->gulf->id, 'name' => 'Morning', 'starts_at' => '07:00', 'ends_at' => '15:00', 'grace_minutes' => 10, 'break_minutes' => 30]);
        $this->night = HrShift::factory()->night()->create(['company_id' => $this->gulf->id, 'grace_minutes' => 0, 'break_minutes' => 0]);
    }

    public function test_with_nothing_rostered_a_day_follows_the_company_hours_as_before(): void
    {
        $day = app(ShiftFor::class)->day($this->person->load('employeeProfile'), CarbonImmutable::parse('2026-12-14', 'UTC'));

        $this->assertSame(ShiftDay::GENERAL, $day->kind);
        $this->assertSame(['09:00', '18:00', 15], [$day->start, $day->end, $day->grace]);
        $this->assertFalse($day->isRostered());

        $this->scan('2026-12-14', '09:20:00', '18:05:00');
        $this->assertSame(DayStatus::LATE, $this->statusOn('2026-12-14')->status);
        $this->assertNull($this->statusOn('2026-12-14')->shiftLabel);
    }

    public function test_a_published_shift_decides_lateness_and_a_draft_does_not(): void
    {
        $pattern = HrRosterPattern::factory()->create(['user_id' => $this->person->id, 'starts_on' => '2026-12-07', 'week' => ['1' => (string) $this->morning->id, '2' => (string) $this->morning->id], 'published_at' => null]);
        $this->scan('2026-12-14', '07:20:00', '15:05:00');

        // A draft counts for nothing: against 09:00 to 18:00 the person left early.
        $this->assertSame(DayStatus::LEFT_EARLY, $this->statusOn('2026-12-14')->status);

        $pattern->update(['published_at' => now()]);
        $status = $this->statusOn('2026-12-14');
        $this->assertSame(DayStatus::LATE, $status->status);
        $this->assertSame('Morning 07:00–15:00', $status->shiftLabel);

        $this->scan('2026-12-15', '06:58:00', '14:30:00');
        $this->assertSame(DayStatus::LEFT_EARLY, $this->statusOn('2026-12-15')->status);
    }

    public function test_a_night_shift_reads_the_morning_after_as_its_own_day(): void
    {
        HrRosterDay::factory()->create(['user_id' => $this->person->id, 'work_date' => '2026-12-14', 'published' => (string) $this->night->id]);
        $day = $this->scan('2026-12-14', '21:55:00', '06:10:00');
        $this->assertSame(DayStatus::PRESENT, $this->statusOn('2026-12-14')->status);

        $day->update(['last_out' => '05:00:00']);
        $this->assertSame(DayStatus::LEFT_EARLY, $this->statusOn('2026-12-14')->status);

        $day->update(['first_in' => '22:20:00', 'last_out' => '06:00:00']);
        $this->assertSame(DayStatus::LATE, $this->statusOn('2026-12-14')->status);

        // A punch at 02:00 on the 15th belongs to the shift of the 14th; one at 09:00 to the 15th.
        $shifts = app(ShiftFor::class);
        $person = $this->person->fresh()->load('employeeProfile');
        $this->assertSame('2026-12-14', $shifts->workDateOf($person, CarbonImmutable::parse('2026-12-15 02:00:00', 'Asia/Dubai'))->toDateString());
        $this->assertSame('2026-12-15', $shifts->workDateOf($person, CarbonImmutable::parse('2026-12-15 09:00:00', 'Asia/Dubai'))->toDateString());

        $hours = $shifts->day($person, CarbonImmutable::parse('2026-12-14', 'UTC'));
        $this->assertSame(480, $hours->expectedMinutes());
        $this->assertTrue($hours->crossesMidnight());
    }

    public function test_a_rostered_day_off_and_a_weekend_shift_change_the_working_days(): void
    {
        HrRosterDay::factory()->create(['user_id' => $this->person->id, 'work_date' => '2026-12-14', 'published' => HrRosterDay::OFF]);
        HrRosterDay::factory()->create(['user_id' => $this->person->id, 'work_date' => '2026-12-12', 'published' => (string) $this->morning->id]);
        HrAttendanceDay::factory()->create(['user_id' => $this->inOman->id, 'scanner_user_id' => 'S2', 'work_date' => '2026-12-12']);
        HrAttendanceDay::factory()->create(['user_id' => $this->inOman->id, 'scanner_user_id' => 'S2', 'work_date' => '2026-12-14']);

        $this->assertSame(DayStatus::OFF, $this->statusOn('2026-12-14')->status);
        $this->assertSame(DayStatus::ABSENT, $this->statusOn('2026-12-12')->status);

        // A public holiday stays off under the weekly pattern, and is worked only when set for that very day.
        HrHoliday::factory()->create(['country' => 'AE', 'date' => '2026-12-10', 'name' => 'SAMPLE holiday']);
        HrRosterPattern::factory()->create(['user_id' => $this->person->id, 'starts_on' => '2026-12-07', 'week' => ['4' => (string) $this->morning->id]]);
        HrAttendanceDay::factory()->create(['user_id' => $this->inOman->id, 'scanner_user_id' => 'S2', 'work_date' => '2026-12-10']);
        $this->assertSame(DayStatus::OFF, $this->statusOn('2026-12-10')->status);

        HrRosterDay::factory()->create(['user_id' => $this->person->id, 'work_date' => '2026-12-10', 'published' => (string) $this->morning->id]);
        $this->assertSame(DayStatus::ABSENT, $this->statusOn('2026-12-10')->status);
    }

    public function test_the_manager_and_the_persons_hr_set_the_roster_and_nobody_else(): void
    {
        $cells = fn (User $who): array => ['cells' => [$who->id => ['2026-12-21' => (string) $this->morning->id, '2026-12-22' => HrRosterDay::OFF]], 'week' => '2026-12-21'];

        $this->actingAsStaff($this->manager)->get(route('hr.attendance.roster', ['week' => '2026-12-21']))->assertOk()->assertSee('Pat Person')->assertDontSee('Omar Oman');
        $this->actingAsStaff($this->manager)->put(route('hr.attendance.roster.days'), $cells($this->person))->assertSessionHas('hr_status');
        $this->assertSame((string) $this->morning->id, HrRosterDay::query()->where('user_id', $this->person->id)->whereDate('work_date', '2026-12-21')->value('draft'));

        // Nobody sets their own, another company's HR is refused, and a person with no team has no roster page.
        $this->actingAsStaff($this->manager)->put(route('hr.attendance.roster.days'), $cells($this->manager))->assertForbidden();
        $this->actingAsStaff($this->omanHr)->put(route('hr.attendance.roster.days'), $cells($this->person))->assertForbidden();
        $this->actingAsStaff($this->omanHr)->get(route('hr.attendance.roster'))->assertOk()->assertDontSee('Pat Person')->assertSee('Omar Oman');
        $this->actingAsStaff($this->person)->get(route('hr.attendance.roster'))->assertForbidden();

        // A shift of another company is refused for an Omani person.
        $this->actingAsStaff($this->omanHr)->put(route('hr.attendance.roster.days'), ['cells' => [$this->inOman->id => ['2026-12-21' => (string) $this->morning->id]]])
            ->assertSessionHas('hr_error');
        $this->assertFalse(HrRosterDay::query()->where('user_id', $this->inOman->id)->exists());

        // Patterns follow the same rule.
        $pattern = ['user_id' => $this->person->id, 'starts_on' => '2026-12-21', 'week' => ['1' => (string) $this->morning->id, '6' => 'off']];
        $this->actingAsStaff($this->omanHr)->post(route('hr.attendance.roster.patterns'), $pattern)->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.attendance.roster.patterns'), $pattern)->assertSessionHas('hr_status');
        $this->assertNull(HrRosterPattern::query()->where('user_id', $this->person->id)->value('published_at'));
    }

    public function test_publishing_makes_the_roster_count_tells_the_people_and_shows_my_shifts(): void
    {
        Notification::fake();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.attendance.roster.days'), ['cells' => [$this->person->id => ['2026-12-17' => (string) $this->morning->id]]]);
        $this->actingAsStaff($this->person)->get(route('hr.attendance.index'))->assertOk()->assertDontSee('My shifts');

        $this->actingAsStaff($this->gulfHr)->get(route('hr.attendance.roster', ['week' => '2026-12-14', 'company' => $this->gulf->id]))->assertOk()->assertSee('Publish (1 change)');
        $this->actingAsStaff($this->gulfHr)->post(route('hr.attendance.roster.publish'), ['company' => $this->gulf->id])->assertSessionHas('hr_status');

        $row = HrRosterDay::query()->where('user_id', $this->person->id)->firstOrFail();
        $this->assertSame([null, (string) $this->morning->id], [$row->draft, $row->published]);
        Notification::assertSentTo($this->person, HrNotice::class, fn (HrNotice $notice): bool => $notice->kind === HrNotice::ROSTER_PUBLISHED);
        Notification::assertNotSentTo($this->inOman, HrNotice::class);

        $this->actingAsStaff($this->person)->get(route('hr.attendance.index'))->assertOk()->assertSee('My shifts')->assertSee('Morning 07:00–15:00')->assertSee('shift-blue', false);

        // Clearing the day goes back to the pattern once published again.
        $this->actingAsStaff($this->gulfHr)->put(route('hr.attendance.roster.days'), ['cells' => [$this->person->id => ['2026-12-17' => '']]]);
        $this->assertSame(HrRosterDay::CLEAR, $row->fresh()->draft);
        $this->actingAsStaff($this->gulfHr)->post(route('hr.attendance.roster.publish'), []);
        $this->assertFalse(HrRosterDay::query()->where('user_id', $this->person->id)->exists());
    }

    public function test_copy_last_week_copies_the_days_set_by_hand_as_drafts(): void
    {
        HrRosterDay::factory()->create(['user_id' => $this->person->id, 'work_date' => '2026-12-08', 'published' => (string) $this->night->id]);

        $this->actingAsStaff($this->manager)->post(route('hr.attendance.roster.copy'), ['week' => '2026-12-14'])->assertSessionHas('hr_status');

        $copied = HrRosterDay::query()->where('user_id', $this->person->id)->whereDate('work_date', '2026-12-15')->firstOrFail();
        $this->assertSame([(string) $this->night->id, null], [$copied->draft, $copied->published]);
    }

    public function test_only_hr_of_the_company_keeps_its_shifts(): void
    {
        $shift = ['company_id' => $this->gulf->id, 'name' => 'Evening', 'starts_at' => '15:00', 'ends_at' => '23:00', 'break_minutes' => 30, 'grace_minutes' => 5, 'colour' => 'teal'];

        $this->actingAsStaff($this->omanHr)->post(route('hr.attendance.shifts.store'), $shift)->assertForbidden();
        $this->actingAsStaff($this->manager)->post(route('hr.attendance.shifts.store'), $shift)->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.attendance.shifts.store'), $shift)->assertSessionHas('hr_status');
        $this->assertTrue(HrShift::query()->where('name', 'Evening')->where('colour', 'teal')->exists());

        $this->actingAsStaff($this->gulfHr)->post(route('hr.attendance.shifts.store'), ['starts_at' => '08:00', 'ends_at' => '08:00'] + $shift)->assertSessionHas('hr_error');
        $this->actingAsStaff($this->omanHr)->put(route('hr.attendance.shifts.update', $this->morning), ['name' => 'Taken', 'starts_at' => '07:00', 'ends_at' => '15:00'])->assertForbidden();
        $this->assertSame('Morning', $this->morning->fresh()->name);
    }

    private function scan(string $date, ?string $in, ?string $out): HrAttendanceDay
    {
        return HrAttendanceDay::factory()->create(['user_id' => $this->person->id, 'scanner_user_id' => 'S1', 'work_date' => $date, 'first_in' => $in, 'last_out' => $out]);
    }

    private function statusOn(string $date): DayStatus
    {
        return app(AttendanceBook::class)->on($this->person->fresh(), CarbonImmutable::parse($date, 'UTC'));
    }
}
