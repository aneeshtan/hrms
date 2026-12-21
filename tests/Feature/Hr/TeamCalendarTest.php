<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\LeaveType;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/** The team calendar: leave, a row a person, for HR and reporting managers. */
class TeamCalendarTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $manager;

    private User $person;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 14 April 2027, 10:00 in Dubai.
        $this->travelTo(CarbonImmutable::parse('2027-04-14 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->manager = User::factory()->role(Role::Manager)->create(['name' => 'Mona Manager']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff', 'reports_to_id' => $this->manager->id]);
        $this->other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other']);

        // Sami: annual leave Monday and Tuesday.
        LeaveRequest::factory()->approved()->create(['user_id' => $this->person->id, 'type' => LeaveType::Annual, 'starts_on' => '2027-04-12', 'ends_on' => '2027-04-13', 'days' => 2]);

        // Omar, who reports to nobody here: sick leave still waiting, on Friday.
        LeaveRequest::factory()->create(['user_id' => $this->other->id, 'type' => LeaveType::Sick, 'starts_on' => '2027-04-16', 'ends_on' => '2027-04-16']);
    }

    public function test_hr_sees_everyone_with_leave_kinds(): void
    {
        $this->actingAsStaff($this->hr)->get(route('hr.index'))->assertOk()->assertSee(route('hr.calendar.index'));

        $this->actingAsStaff($this->hr)->get(route('hr.calendar.index'))->assertOk()
            ->assertSee('12 Apr to 18 Apr 2027')
            ->assertSeeInOrder(['Hana HR', 'Mona Manager', 'Omar Other', 'Sami Staff'])
            ->assertSee('Annual leave')
            ->assertSee('Sick leave')
            ->assertSee('Asked for, not yet decided');
    }

    public function test_a_reporting_manager_sees_only_their_reports_and_not_the_kind_of_leave(): void
    {
        $this->actingAsStaff($this->manager)->get(route('hr.calendar.index'))->assertOk()
            ->assertSee('Mona Manager')
            ->assertSee('Sami Staff')
            ->assertDontSee('Omar Other')
            ->assertDontSee('Hana HR')
            ->assertDontSee('Annual leave');
    }

    public function test_someone_with_no_team_cannot_open_it(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.calendar.index'))->assertForbidden();
        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()->assertDontSee(route('hr.calendar.index'));
    }

    public function test_the_month_view_and_moving_between_periods(): void
    {
        $this->actingAsStaff($this->hr)->get(route('hr.calendar.index', ['view' => 'month']))->assertOk()
            ->assertSee('April 2027')
            ->assertSee(route('hr.calendar.index', ['view' => 'week', 'date' => '2027-04-30']))
            ->assertSee('Annual leave')
            ->assertSee(route('hr.calendar.index', ['view' => 'month', 'date' => '2027-05-01']));

        $this->actingAsStaff($this->hr)->get(route('hr.calendar.index', ['view' => 'week', 'date' => '2027-04-21']))->assertOk()
            ->assertSee('19 Apr to 25 Apr 2027')
            ->assertSee('Back to today')
            ->assertSee('Nobody has leave in this period.')
            ->assertDontSee('Annual leave');

        $this->actingAsStaff($this->hr)->get(route('hr.calendar.index', ['date' => 'next week']))->assertSessionHasErrors('date');
    }
}
