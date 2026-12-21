<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Attendance\DayStatus;
use App\Models\AuditLog;
use App\Models\EmployeeProfile;
use App\Models\HrAttendanceDay;
use App\Models\HrAttendanceImport;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Nobody is asked about missed days until HR starts door attendance. */
class DoorStartTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-16 06:00:00', 'UTC'));
        config(['hr.attendance.counts_from' => null]);
        $this->hr = User::factory()->role(Role::HumanResources)->create();
        $this->person = User::factory()->role(Role::Employee)->create();
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'scanner_user_id' => '220', 'joined_on' => '2024-01-01']);
        $day = ['user_id' => $this->person->id, 'scanner_user_id' => '220'];
        HrAttendanceDay::factory()->absent()->create([...$day, 'work_date' => '2026-12-14']);
        HrAttendanceDay::factory()->create([...$day, 'work_date' => '2026-12-15', 'first_in' => '11:30:00', 'last_out' => null]);
    }

    public function test_before_the_start_nobody_is_absent_late_or_asked_to_explain(): void
    {
        $page = $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()
            ->assertDontSee('of attendance')->assertSee('Door attendance has not started yet');
        $this->assertSame([], $page->viewData('overview')['todo']);

        $month = $this->actingAsStaff($this->person)->get(route('hr.attendance.index'))->assertOk()
            ->assertSee('you have nothing to explain')->assertDontSee('Send explanation')->viewData('myMonth');
        $this->assertSame(DayStatus::NOT_COUNTED, $month['2026-12-14']->status);
        $this->assertSame(DayStatus::PRESENT, $month['2026-12-15']->status);

        $this->actingAsStaff($this->person)->post(route('hr.attendance.explanations.store'), ['work_date' => '2026-12-14', 'reason' => 'I was in.'])->assertSessionHas('hr_error');
        $this->artisan('hr:attendance-digest')->expectsOutputToContain('No digest sent')->assertSuccessful();
        $this->assertSame(0, $this->hr->notifications()->count());
    }

    public function test_it_starts_only_when_the_report_arrives_on_its_own_and_staff_were_told(): void
    {
        $this->reports(HrAttendanceImport::UPLOAD, 8);
        $this->start('2026-12-17')->assertSessionHas('hr_error');

        $this->reports(HrAttendanceImport::API, 6);
        $this->start('2026-12-17', told: false)->assertSessionHasErrors('told');
        $this->start('2026-12-14')->assertSessionHas('hr_error');
        $this->actingAsStaff($this->hr)->get(route('hr.attendance.index'))->assertSee('First day that counts');
        $this->actingAsStaff($this->person)->put(route('hr.attendance.start'), ['counts_from' => '2026-12-17', 'told' => 1])->assertForbidden();

        $this->start('2026-12-17')->assertSessionHas('hr_status')->assertSessionMissing('hr_error');
        $this->assertTrue(AuditLog::query()->where('action', 'hr_door_attendance_started')->exists());
        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertSee('Door attendance starts on 17 December');

        // The day after a missed day that counts, only that day is asked about.
        $this->travelTo(CarbonImmutable::parse('2026-12-18 06:00:00', 'UTC'));
        HrAttendanceDay::factory()->absent()->create(['user_id' => $this->person->id, 'scanner_user_id' => '220', 'work_date' => '2026-12-17']);
        $todo = $this->actingAsStaff($this->person)->get(route('hr.index'))->viewData('overview')['todo'];
        $this->assertSame(['Explain a day of attendance'], array_column($todo, 'title'));
        $this->assertStringContainsString('17 Dec', $todo[0]['detail']);

        $this->actingAsStaff($this->hr)->put(route('hr.attendance.start'), ['stop' => 1])->assertSessionHas('hr_status');
        $this->assertSame([], $this->actingAsStaff($this->person)->get(route('hr.index'))->viewData('overview')['todo']);
    }

    private function start(string $from, bool $told = true): TestResponse
    {
        return $this->actingAsStaff($this->hr)->put(route('hr.attendance.start'), ['counts_from' => $from] + ($told ? ['told' => 1] : []));
    }

    private function reports(string $source, int $days): void
    {
        foreach (range(0, $days - 1) as $ago) {
            HrAttendanceImport::factory()->create(['source' => $source, 'rows_read' => 20, 'created_at' => now()->subDays($ago)]);
        }
    }
}
