<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Attendance\AttendanceBook;
use App\Hr\Attendance\AttendanceSettings;
use App\Hr\Attendance\AttendanceSummary;
use App\Hr\Attendance\DayStatus;
use App\Hr\LeaveStatus;
use App\Hr\LeaveType;
use App\Hr\Payroll\PayrollRuns;
use App\Models\EmployeeProfile;
use App\Models\HrAttendanceDay;
use App\Models\HrAttendanceExplanation;
use App\Models\HrCompany;
use App\Models\HrGrade;
use App\Models\HrHoliday;
use App\Models\HrLeaveType;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/** How a day's status is worked out, explanations, overtime and the month for payroll. */
class AttendanceStatusTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $manager;

    private User $person;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 16 December 2026, 10:00 in Dubai.
        $this->travelTo(CarbonImmutable::parse('2026-12-16 06:00:00', 'UTC'));
        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->manager = User::factory()->role(Role::Employee)->create(['name' => 'Mona Manager']);
        $this->person = User::factory()->role(Role::Employee)->reportsTo($this->manager)->create(['name' => 'Pat Person']);
        $this->other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other']);
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'scanner_user_id' => 'S1', 'joined_on' => '2025-01-01']);
        EmployeeProfile::factory()->create(['user_id' => $this->other->id, 'scanner_user_id' => 'S2', 'joined_on' => '2025-01-01']);
    }

    public function test_approved_leave_overrides_a_scanner_absence_and_weekends_and_holidays_are_days_off(): void
    {
        $this->scan('2026-12-14', null, null, 'Absence');
        $this->scan('2026-12-12', null, null, 'Absence');
        LeaveRequest::factory()->approved()->create(['user_id' => $this->person->id, 'starts_on' => '2026-12-14', 'ends_on' => '2026-12-14']);

        $this->assertSame(DayStatus::LEAVE, $this->statusOn('2026-12-14')->status);
        $this->assertSame(DayStatus::OFF, $this->statusOn('2026-12-12')->status);
        $this->assertSame(DayStatus::OFF, $this->statusOn('2026-12-13')->status);

        // Someone placed in a company follows its working week and confirmed holidays.
        $company = HrCompany::factory()->create(['country' => 'AE', 'work_pattern' => 'mon_fri']);
        $this->person->employeeProfile()->update(['company_id' => $company->id]);
        HrHoliday::factory()->create(['country' => 'AE', 'date' => '2026-12-10', 'name' => 'SAMPLE holiday']);
        $this->scan('2026-12-10', null, null, 'Absence');
        $this->scan('2026-12-09', null, null, 'Absence');

        $this->assertSame(DayStatus::OFF, $this->statusOn('2026-12-10')->status);
        $this->assertSame(DayStatus::ABSENT, $this->statusOn('2026-12-09')->status);

        // A half day of leave is noted.
        LeaveRequest::factory()->approved()->create(['user_id' => $this->person->id, 'starts_on' => '2026-12-09', 'ends_on' => '2026-12-09', 'half_day' => true, 'days' => 0.5]);
        $halfDay = $this->statusOn('2026-12-09');
        $this->assertSame(DayStatus::LEAVE, $halfDay->status);
        $this->assertSame('Annual leave, half day', $halfDay->label());
        $this->assertSame('H', $halfDay->letter());
    }

    public function test_late_arrivals_count_after_the_grace_minutes_and_can_be_switched_off(): void
    {
        $this->scan('2026-12-14', '09:14:59', '18:05:00');
        $this->scan('2026-12-15', '09:20:00', '18:05:00');
        $this->scan('2026-12-11', '08:50:00', '17:00:00');

        $this->assertSame(DayStatus::PRESENT, $this->statusOn('2026-12-14')->status);
        $this->assertSame(DayStatus::LATE, $this->statusOn('2026-12-15')->status);
        $this->assertSame(DayStatus::LEFT_EARLY, $this->statusOn('2026-12-11')->status);

        app(AttendanceSettings::class)->save(['default' => ['start' => '09:00', 'end' => '18:00', 'grace' => 30, 'overtime_types' => ['labour']]], true, $this->hr);
        $this->assertSame(DayStatus::PRESENT, $this->statusOn('2026-12-15')->status);

        app(AttendanceSettings::class)->save(['default' => ['start' => '09:00', 'end' => '18:00', 'grace' => 0, 'overtime_types' => ['labour']]], false, $this->hr);
        $this->assertSame(DayStatus::PRESENT, $this->statusOn('2026-12-15')->status);

        // A company's own hours apply to its people.
        $company = HrCompany::factory()->create();
        $this->person->employeeProfile()->update(['company_id' => $company->id]);
        app(AttendanceSettings::class)->save([
            'default' => ['start' => '09:00', 'end' => '18:00', 'grace' => 0],
            (string) $company->id => ['start' => '10:00', 'end' => '19:00', 'grace' => 0],
        ], true, $this->hr);
        $this->assertSame(DayStatus::LEFT_EARLY, $this->statusOn('2026-12-15')->status);
        $this->scan('2026-12-08', '09:59:00', '19:00:00');
        $this->assertSame(DayStatus::PRESENT, $this->statusOn('2026-12-08')->status);
    }

    public function test_a_missing_punch_out_shows_the_next_day_or_two_hours_after_closing(): void
    {
        $this->scan('2026-12-15', '08:30:00', null, 'Missing Punch Out');
        $this->scan('2026-12-16', '08:30:00', null, 'Missing Punch Out');

        $this->assertSame(DayStatus::MISSING_OUT, $this->statusOn('2026-12-15')->status);
        $this->assertSame(DayStatus::PRESENT, $this->statusOn('2026-12-16')->status);

        $this->travelTo(CarbonImmutable::parse('2026-12-16 16:01:00', 'UTC'));
        $this->assertSame(DayStatus::MISSING_OUT, $this->statusOn('2026-12-16')->status);
    }

    public function test_absence_needs_scanner_data_for_the_day_and_a_scanner_id(): void
    {
        $this->assertSame(DayStatus::NO_DATA, $this->statusOn('2026-12-15')->status);

        $this->scan('2026-12-15', '08:30:00', '18:00:00', null, 'S2');
        $this->assertSame(DayStatus::ABSENT, $this->statusOn('2026-12-15')->status);

        $this->person->employeeProfile()->update(['scanner_user_id' => null]);
        $this->assertSame(DayStatus::NOT_LINKED, $this->statusOn('2026-12-15')->status);

        $this->person->employeeProfile()->update(['scanner_user_id' => 'S1', 'joined_on' => '2026-12-16']);
        $this->assertSame(DayStatus::NOT_EMPLOYED, $this->statusOn('2026-12-15')->status);
    }

    public function test_a_person_explains_a_day_and_their_manager_accepts_it(): void
    {
        $this->scan('2026-12-15', null, null, 'Absence');
        $this->scan('2026-12-14', '08:30:00', '18:00:00');

        $explain = fn (User $user, array $data) => $this->actingAsStaff($user)->post(route('hr.attendance.explanations.store'), $data);

        $explain($this->person, ['work_date' => '2026-12-14', 'reason' => 'Nothing'])->assertSessionHas('hr_error');
        $explain($this->person, ['work_date' => '2026-12-15'])->assertSessionHasErrors('reason');
        $explain($this->person, ['work_date' => '2026-12-15', 'reason' => 'Visited a customer site all day', 'corrected_in' => '09:00', 'corrected_out' => '17:30'])
            ->assertRedirect(route('hr.attendance.index').'#my-month')->assertSessionHas('hr_status');
        $explain($this->person, ['work_date' => '2026-12-15', 'reason' => 'Again'])->assertSessionHas('hr_error', 'You already explained 15 Dec 2026.');

        $explanation = HrAttendanceExplanation::query()->sole();
        $this->assertSame(DayStatus::ABSENT, $explanation->original_status);
        $this->assertSame('09:00:00', $explanation->corrected_in);
        $bell = $this->manager->unreadNotifications()->sole();
        $this->assertSame(HrNotice::ATTENDANCE_EXPLAIN_REQUESTED, $bell->data['kind']);
        $this->assertSame('Attendance explained by Pat Person', $bell->data['title']);

        $decide = fn (User $user, string $decision) => $this->actingAsStaff($user)->put(route('hr.attendance.explanations.decide', $explanation), ['decision' => $decision]);
        $decide($this->person, 'accept')->assertForbidden();
        $decide($this->other, 'accept')->assertForbidden();

        $this->actingAsStaff($this->manager)->get(route('hr.attendance.index'))->assertOk()
            ->assertSee('Explanations waiting (1)')->assertSee('Visited a customer site all day');

        $decide($this->manager, 'accept')->assertRedirect(route('hr.attendance.index').'#explanations')->assertSessionHas('hr_status');
        $decide($this->manager, 'reject')->assertSessionHas('hr_error', 'This explanation was already accepted.');

        $status = $this->statusOn('2026-12-15');
        $this->assertSame(DayStatus::EXPLAINED, $status->status);
        $this->assertSame(DayStatus::ABSENT, $status->original);
        $this->assertSame('Explained (was absent, not explained)', $status->label());
        $this->assertSame('09:00 – 17:30', $status->times());
        $this->assertNull(HrAttendanceDay::query()->where('work_date', 'like', '2026-12-15%')->value('first_in'));
        $this->assertSame(HrNotice::ATTENDANCE_EXPLAIN_DECIDED, $this->person->unreadNotifications()->sole()->data['kind']);
    }

    public function test_overtime_is_approved_for_people_paid_overtime_and_others_get_comp_off_instead(): void
    {
        $this->person->employeeProfile()->update(['employment_type' => 'labour']);
        $labourDay = $this->scan('2026-12-15', '08:00:00', '19:30:00', null, 'S1', 90);
        $this->other->forceFill(['reports_to_id' => $this->manager->id])->save();
        $officeDay = $this->scan('2026-12-15', '08:00:00', '19:30:00', null, 'S2', 90);

        $approve = fn (User $user, HrAttendanceDay $day, int $minutes) => $this->actingAsStaff($user)->put(route('hr.attendance.overtime.decide', $day), ['approved_minutes' => $minutes]);

        $this->actingAsStaff($this->manager)->get(route('hr.attendance.index', ['date' => '2026-12-15']))->assertOk()->assertSee('Overtime to approve (1)')->assertSee('comp off instead');

        $approve($this->person, $labourDay, 90)->assertForbidden();
        $approve($this->manager, $labourDay, 120)->assertSessionHas('hr_error');
        $approve($this->manager, $labourDay, 60)->assertSessionHas('hr_status');
        $this->assertSame(60, $labourDay->fresh()->overtime_approved_minutes);
        $approve($this->manager, $officeDay, 60)->assertSessionHas('hr_error', 'Omar Other is not paid overtime: their time is given back as comp off instead.');

        $this->actingAsStaff($this->other)->get(route('hr.attendance.index'))->assertOk()->assertSee('Comp off instead');

        // HR lists grades that are paid overtime too.
        $grade = HrGrade::factory()->create(['code' => 'A']);
        $this->other->employeeProfile()->update(['grade_id' => $grade->id]);
        app(AttendanceSettings::class)->save(['default' => ['start' => '09:00', 'end' => '18:00', 'grace' => 15, 'overtime_types' => ['labour'], 'overtime_grades' => 'a, b']], true, $this->hr);
        $approve($this->manager, $officeDay, 30)->assertSessionHasNoErrors()->assertSessionMissing('hr_error')->assertSessionHas('hr_status');
        $this->assertSame(30, $officeDay->fresh()->overtime_approved_minutes);
    }

    public function test_for_month_gives_payroll_its_figures(): void
    {
        $this->person->employeeProfile()->update(['employment_type' => 'labour']);
        $this->scan('2026-11-02', '08:55:00', '18:00:00');
        $this->scan('2026-11-03', '10:00:00', '18:00:00');
        $this->scan('2026-11-04', null, null, 'Absence');
        $this->scan('2026-11-05', null, null, 'Absence');
        $this->scan('2026-11-06', '13:00:00', '18:00:00');
        $this->scan('2026-11-09', '08:00:00', '19:30:00', null, 'S1', 90)->update(['overtime_approved_minutes' => 90]);
        $this->scan('2026-11-10', '08:30:00', null, 'Missing Punch Out');
        $this->scan('2026-11-16', null, null, 'Absence');
        LeaveRequest::factory()->create(['user_id' => $this->person->id, 'type' => LeaveType::Unpaid, 'starts_on' => '2026-11-05', 'ends_on' => '2026-11-05', 'status' => LeaveStatus::Approved]);
        LeaveRequest::factory()->create(['user_id' => $this->person->id, 'type' => LeaveType::Annual, 'starts_on' => '2026-11-06', 'ends_on' => '2026-11-06', 'half_day' => true, 'days' => 0.5, 'status' => LeaveStatus::Approved]);
        LeaveRequest::factory()->create(['user_id' => $this->person->id, 'type' => LeaveType::Unpaid, 'starts_on' => '2026-11-16', 'ends_on' => '2026-11-16', 'half_day' => true, 'days' => 0.5, 'status' => LeaveStatus::Approved]);

        $summary = AttendanceSummary::forMonth($this->person->fresh(), 2026, 11);

        $this->assertSame(21, $summary['working_days']);
        $this->assertSame(4.5, $summary['present_days']);
        $this->assertSame(1.5, $summary['unexplained_absence_days']);
        $this->assertSame(1, $summary['late_days']);
        $this->assertSame(1.5, $summary['overtime_hours_approved']);
        $this->assertSame(1.5, $summary['unpaid_leave_days']);
        $this->assertSame(['working_days', 'present_days', 'unexplained_absence_days', 'late_days', 'overtime_hours_approved', 'unpaid_leave_days'], array_keys($summary));
    }

    public function test_half_paid_leave_counts_half_a_day_unpaid_as_payroll_does(): void
    {
        HrLeaveType::factory()->create(['key' => 'study', 'label' => 'Study leave', 'paid' => 'half']);
        LeaveRequest::factory()->create(['user_id' => $this->person->id, 'type' => 'study', 'starts_on' => '2026-11-02', 'ends_on' => '2026-11-03', 'days' => 2, 'status' => LeaveStatus::Approved]);
        LeaveRequest::factory()->create(['user_id' => $this->person->id, 'type' => 'study', 'starts_on' => '2026-11-04', 'ends_on' => '2026-11-04', 'half_day' => true, 'days' => 0.5, 'status' => LeaveStatus::Approved]);
        LeaveRequest::factory()->create(['user_id' => $this->person->id, 'type' => LeaveType::Unpaid, 'starts_on' => '2026-11-05', 'ends_on' => '2026-11-05', 'days' => 1, 'status' => LeaveStatus::Approved]);
        LeaveRequest::factory()->create(['user_id' => $this->person->id, 'type' => LeaveType::Annual, 'starts_on' => '2026-11-06', 'ends_on' => '2026-11-06', 'days' => 1, 'status' => LeaveStatus::Approved]);

        $summary = AttendanceSummary::forMonth($this->person->fresh(), 2026, 11);
        [$payroll] = app(PayrollRuns::class)->unpaidLeave($this->person->fresh()->load('employeeProfile'), CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30'));

        $this->assertSame(0.5, $this->statusOn('2026-11-02')->unpaidLeaveShare());
        $this->assertSame(0.25, $this->statusOn('2026-11-04')->unpaidLeaveShare());
        $this->assertSame(2.25, $summary['unpaid_leave_days']);
        $this->assertSame($payroll, $summary['unpaid_leave_days']);
    }

    private function scan(string $date, ?string $in, ?string $out, ?string $exceptions = null, string $scannerId = 'S1', int $overtime = 0): HrAttendanceDay
    {
        return HrAttendanceDay::factory()->create([
            'user_id' => EmployeeProfile::query()->where('scanner_user_id', $scannerId)->value('user_id'),
            'scanner_user_id' => $scannerId,
            'work_date' => $date,
            'first_in' => $in,
            'last_out' => $out,
            'overtime_minutes' => $overtime,
            'scanner_exceptions' => $exceptions,
        ]);
    }

    private function statusOn(string $date): DayStatus
    {
        return app(AttendanceBook::class)->on($this->person->fresh(), CarbonImmutable::parse($date, 'UTC'));
    }
}
