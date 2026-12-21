<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Models\HrHoliday;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class SidebarAndHolidaysTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_sidebar_lists_the_hr_centre_pages_each_person_may_open(): void
    {
        $hr = User::factory()->role(Role::HumanResources)->create();
        $staff = User::factory()->role(Role::Employee)->create();

        $this->actingAsStaff($staff)->get(route('hr.attendance.index'))->assertOk()
            ->assertSee('data-hr-nav', false)
            ->assertSee(route('hr.travel.index'), false)
            ->assertSee(route('hr.learning.index'), false)
            ->assertDontSee(route('hr.payroll.index'), false)
            ->assertDontSee('>HR desk<', false);
        // Leaving is a tab of HR requests, not a page in anyone's menu; on it, HR requests is the page marked active.
        $this->actingAsStaff($hr)->get(route('hr.index'))->assertDontSee(route('hr.exits.index'), false);
        $this->assertMatchesRegularExpression('#href="'.preg_quote(route('hr.requests.index'), '#').'" class="hrc-nav-item active"#', $this->actingAsStaff($staff)->get(route('hr.exits.index'))->assertOk()->assertSee('data-hr-start="tab-exit"', false)->getContent());
        $this->assertMatchesRegularExpression('#href="'.preg_quote(route('hr.people.file', $staff), '#').'" class="hrc-nav-item active"#', $this->actingAsStaff($staff)->get(route('hr.people.file', $staff))->assertOk()->getContent());

        $page = $this->actingAsStaff($hr)->get(route('hr.payroll.index'))->assertOk()
            ->assertSee('>HR desk<', false)
            ->assertSee(route('hr.organisation.index'), false);

        // The page being looked at is the one marked active, not HR Centre.
        $this->assertMatchesRegularExpression('#href="'.preg_quote(route('hr.payroll.index'), '#').'" class="hrc-nav-item active"#', $page->getContent());
        $this->assertDoesNotMatchRegularExpression('#href="'.preg_quote(route('hr.index'), '#').'" class="hrc-nav-item active"#', $page->getContent());
    }

    public function test_the_uae_public_holidays_are_there_from_the_start(): void
    {
        $holidays = HrHoliday::query()->where('country', 'AE')->get()->keyBy(fn (HrHoliday $holiday): string => $holiday->date->toDateString());

        $this->assertSame('National Day', $holidays['2027-12-02']->name);
        $this->assertTrue($holidays['2027-12-02']->isConfirmed());
        $this->assertTrue($holidays['2027-01-01']->isConfirmed());
        // Moon-sighted holidays wait as drafts for HR to confirm once the government announces them.
        $this->assertFalse($holidays['2027-03-10']->isConfirmed());
        $this->assertFalse($holidays['2027-05-16']->isConfirmed());
    }
}
