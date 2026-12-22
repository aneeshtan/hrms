<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Guide\HrGuide;
use App\Hr\HrPages;
use App\Hr\HrSections;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Feature\Edition\HrEditionTest;
use Tests\TestCase;

/**
 * The guide to the People area: everyone on staff opens it, each sees only the pages they may open, every page of the
 * area has an entry with its picture, and the shell links it from the sidebar and the header.
 */
class GuideTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_every_page_of_the_people_area_has_a_guide_entry_with_its_picture(): void
    {
        foreach (HrPages::PAGES as $page) {
            if ($page['route'] === 'hr.guide.index') {
                continue;
            }

            $this->assertArrayHasKey($page['route'], HrGuide::ENTRIES, $page['label'].' has no guide entry.');
            $this->assertFileExists(public_path('assets/images/hr-guide/'.HrGuide::ENTRIES[$page['route']]['image'].'.webp'));
        }
    }

    public function test_an_employee_reads_only_the_pages_they_may_open_and_hr_reads_the_hr_desk_too(): void
    {
        $employee = User::factory()->role(Role::Employee)->create();
        $hr = User::factory()->role(Role::HumanResources)->create();

        $this->actingAsStaff($employee)->get(route('hr.guide.index'))->assertOk()
            ->assertSee('id="guide-hr-centre"', false)
            ->assertSee('id="guide-travel-and-expenses"', false)
            ->assertSee('assets/images/hr-guide/hr-centre.webp', false)
            ->assertDontSee('id="guide-payroll"', false)
            ->assertDontSee('id="guide-organisation"', false);

        $this->actingAsStaff($hr)->get(route('hr.guide.index'))->assertOk()
            ->assertSee('id="guide-payroll"', false)
            ->assertSee('id="guide-organisation"', false)
            ->assertSee('Who uses it');
    }

    public function test_the_shell_links_the_guide_from_the_sidebar_and_the_header(): void
    {
        config(['hr.brand' => HrEditionTest::acmeBrand()]);
        $employee = User::factory()->role(Role::Employee)->create();

        $this->actingAsStaff($employee)->get(route('hr.index'))->assertOk()
            ->assertSee('class="hr-shell-guide"', false)
            ->assertSee('<span class="hrc-nav-label">Guide</span>', false);

        $this->actingAsStaff($employee)->get(route('hr.guide.index'))->assertOk()->assertSee('id="guide-live-office"', false);
    }

    public function test_the_guide_leaves_out_the_sections_hr_turned_off(): void
    {
        $hr = User::factory()->role(Role::HumanResources)->create();
        $guide = fn () => $this->actingAsStaff($hr)->get(route('hr.guide.index'))->assertOk();

        $guide()->assertSee('id="guide-world-map"', false)->assertSee('id="guide-travel-and-expenses"', false)
            ->assertSee('your leave balance, your attendance this month and shortcuts')->assertSee('approved leave, trips and public holidays');

        $on = array_values(array_diff(array_keys(HrSections::SECTIONS), ['world', 'travel', 'attendance']));
        $this->actingAsStaff($hr)->put(route('hr.setup.sections'), ['on' => $on])->assertSessionHas('hr_status');

        $guide()->assertDontSee('id="guide-world-map"', false)->assertDontSee('id="guide-travel-and-expenses"', false)->assertDontSee('id="guide-attendance"', false)
            ->assertSee('your leave balance and shortcuts')->assertSee('approved leave and public holidays')
            ->assertDontSee('[[', false);
        $this->actingAsStaff($hr)->get(route('hr.world.index'))->assertRedirect(route('hr.index'));
    }

    public function test_an_employee_reads_only_the_steps_they_can_take(): void
    {
        $employee = User::factory()->role(Role::Employee)->create();
        $hr = User::factory()->role(Role::HumanResources)->create();

        $this->actingAsStaff($employee)->get(route('hr.guide.index'))->assertOk()
            ->assertSee('Open a course from your list')->assertDontSee('HR sees completion by course')
            ->assertDontSee('Waiting for your decision')->assertDontSee('HR uploads the scanner file')->assertDontSee('lead:', false)->assertDontSee('hr:', false);
        $this->actingAsStaff($hr)->get(route('hr.guide.index'))->assertOk()
            ->assertSee('HR sees completion by course')->assertSee('Waiting for your decision')->assertDontSee('lead:', false);

        $reporter = User::factory()->role(Role::Employee)->create(['reports_to_id' => $employee->id]);
        $this->assertNotNull($reporter);
        $this->actingAsStaff($employee)->get(route('hr.guide.index'))->assertOk()
            ->assertSee('Waiting for your decision')->assertDontSee('HR sees completion by course');
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->get(route('hr.guide.index'))->assertRedirect();
    }
}
