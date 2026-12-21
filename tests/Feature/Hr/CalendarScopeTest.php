<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\LeaveType;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * The team calendar in a group of several companies: HR see the people they look after with the kind of leave, a
 * country manager reads their country without it, HR of the whole group start on one company, and rows come fifty
 * people a page.
 */
class CalendarScopeTest extends TestCase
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

        // Wednesday 14 April 2027, 10:00 in Dubai.
        $this->travelTo(CarbonImmutable::parse('2027-04-14 06:00:00', 'UTC'));

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);

        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        $this->gulfHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Aisha Gulf']);
        HrAccessGrant::factory()->holder($this->gulfHr)->country('AE')->create();
        $this->omanViewer = User::factory()->role(Role::Manager)->create(['name' => 'Victor Viewer']);
        HrAccessGrant::factory()->holder($this->omanViewer)->country('OM')->viewer()->create();

        $this->inGulf = $this->staffIn($this->gulf, 'Sami Gulf');
        $this->inOman = $this->staffIn($this->oman, 'Omar Oman');

        foreach ([$this->inGulf, $this->inOman] as $person) {
            LeaveRequest::factory()->approved()->create(['user_id' => $person->id, 'type' => LeaveType::Annual, 'starts_on' => '2027-04-12', 'ends_on' => '2027-04-13', 'days' => 2]);
        }
    }

    private function staffIn(HrCompany $company, string $name): User
    {
        $user = User::factory()->role(Role::Employee)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id]);

        return $user;
    }

    public function test_country_hr_see_their_people_with_the_kind_of_leave(): void
    {
        $this->actingAsStaff($this->gulfHr)->get(route('hr.calendar.index'))->assertOk()
            ->assertSee('Sami Gulf')
            ->assertSee('Annual leave')
            ->assertDontSee('Omar Oman')
            ->assertDontSee('Gina Group');
    }

    public function test_a_country_manager_reads_their_country_without_the_kind_of_leave(): void
    {
        $this->actingAsStaff($this->omanViewer)->get(route('hr.calendar.index'))->assertOk()
            ->assertSee('Omar Oman')
            ->assertSee('Approved leave')
            ->assertDontSee('Annual leave')
            ->assertDontSee('Sami Gulf');
    }

    public function test_group_hr_start_on_one_company_and_can_choose_everyone(): void
    {
        $this->actingAsStaff($this->groupHr)->get(route('hr.calendar.index'))->assertOk()
            ->assertSee('SAMPLE Oman')
            ->assertSee('Sami Gulf')
            ->assertDontSee('Omar Oman');

        $this->actingAsStaff($this->groupHr)->get(route('hr.calendar.index', ['company' => 'all']))->assertOk()
            ->assertSee('Sami Gulf')
            ->assertSee('Omar Oman')
            ->assertSee('Gina Group')
            ->assertSee(route('hr.calendar.index', ['view' => 'month', 'date' => '2027-04-12', 'company' => 'all']));

        $this->actingAsStaff($this->groupHr)->get(route('hr.calendar.index', ['company' => $this->oman->id]))->assertOk()
            ->assertSee('Omar Oman')
            ->assertDontSee('Sami Gulf');
    }

    public function test_rows_come_fifty_people_a_page_and_can_be_searched(): void
    {
        // Their own row is shown too: 52 here, Sami Gulf and Aisha Gulf herself.
        foreach (range(1, 52) as $n) {
            $this->staffIn($this->gulf, sprintf('SAMPLE Person %02d', $n));
        }

        $this->actingAsStaff($this->gulfHr)->get(route('hr.calendar.index'))->assertOk()
            ->assertSee('Page 1 of 2, 54 people in all', false)
            ->assertDontSee('Sami Gulf');
        $this->actingAsStaff($this->gulfHr)->get(route('hr.calendar.index', ['page' => 2]))->assertOk()->assertSee('Sami Gulf');
        $this->actingAsStaff($this->gulfHr)->get(route('hr.calendar.index', ['q' => 'Sami']))->assertOk()
            ->assertSee('Sami Gulf')
            ->assertDontSee('SAMPLE Person 01');
    }
}
