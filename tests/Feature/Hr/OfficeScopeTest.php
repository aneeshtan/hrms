<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\HrPages;
use App\Hr\Office\SiteFloor;
use App\Models\AuditLog;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\OfficeLayout;
use App\Models\User;
use App\Team\OfficeFloor;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Feature\Edition\HrEditionTest;
use Tests\TestCase;

/**
 * Who opens and changes which site on the Live office page: HR and viewers within their scope,
 * administrators everywhere, and everyone else only the floor plan of their own unit. One site's plan never shows on
 * another, and the single shared office plan is left alone.
 */
class OfficeScopeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $gulfBranch;

    private HrCompany $oman;

    private User $inGulf;

    private User $inBranch;

    private User $inOman;

    protected function setUp(): void
    {
        parent::setUp();
        config(['hr.brand' => HrEditionTest::acmeBrand()]);

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE', 'timezone' => 'Asia/Dubai']);
        $this->gulfBranch = HrCompany::factory()->branchOf($this->gulf)->create(['name' => 'SAMPLE Gulf Abu Dhabi']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM', 'timezone' => 'Asia/Muscat']);

        $this->inGulf = $this->staffIn($this->gulf, 'SAMPLE Gulf Person');
        $this->inBranch = $this->staffIn($this->gulfBranch, 'SAMPLE Branch Person');
        $this->inOman = $this->staffIn($this->oman, 'SAMPLE Oman Person');
    }

    private function staffIn(HrCompany $company, string $name, Role $role = Role::Employee): User
    {
        $user = User::factory()->role($role)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id]);

        return $user;
    }

    private function countryHr(string $country, bool $viewer = false): User
    {
        $user = User::factory()->role($viewer ? Role::Manager : Role::HumanResources)->create();
        $grant = HrAccessGrant::factory()->holder($user)->country($country);
        ($viewer ? $grant->viewer() : $grant)->create();

        return $user;
    }

    /** @return array<string, mixed> */
    private function seat(string $id, ?int $userId): array
    {
        return ['op' => 'upsert', 'id' => $id, 'item' => ['type' => 'seat', 'x' => 600, 'y' => 700, 'r' => 0, 'user_id' => $userId]];
    }

    public function test_group_hr_opens_every_site_with_both_tabs_and_changes_any_plan(): void
    {
        $hr = User::factory()->role(Role::HumanResources)->create();

        $page = $this->actingAsStaff($hr)->get(route('hr.office.index', ['company' => $this->oman->id]))
            ->assertOk()
            ->assertSee('data-office-tab="live"', false)
            ->assertSee('id="office-today"', false)
            ->assertSee('data-ol-mode="arrange"', false)
            ->assertSee(route('hr.office.today', $this->oman->id), false)
            ->assertSee('UTC+04:00');
        foreach (['SAMPLE Gulf', 'SAMPLE Gulf Abu Dhabi', 'SAMPLE Oman'] as $name) {
            $page->assertSee('>'.$name, false);
        }
        $page->assertDontSee('Example Company');

        foreach ([$this->gulf, $this->gulfBranch, $this->oman] as $site) {
            $this->actingAsStaff($hr)->getJson(route('hr.office.today', $site->id))->assertOk()->assertJsonPath('data.site.id', $site->id);
            $this->actingAsStaff($hr)->getJson(route('hr.office.plan.show', $site->id))->assertOk()->assertJsonPath('site.id', $site->id);
        }

        $this->actingAsStaff($hr)->patchJson(route('hr.office.plan.update', $this->oman->id), ['ops' => [$this->seat('seat-extra-1', $this->inOman->id)]])
            ->assertOk()
            ->assertJsonPath('version', 1);
        $this->assertSame($this->oman->id, OfficeLayout::query()->sole()->company_id);
        $this->assertTrue(AuditLog::query()->where('action', 'office_layout_saved')->exists());
    }

    public function test_country_hr_reaches_the_sites_of_their_country_and_is_refused_the_rest(): void
    {
        $hr = $this->countryHr('AE');

        $page = $this->actingAsStaff($hr)->get(route('hr.office.index'))->assertOk();
        $page->assertSee('>SAMPLE Gulf', false)->assertSee('>SAMPLE Gulf Abu Dhabi', false)->assertDontSee('SAMPLE Oman');

        $this->actingAsStaff($hr)->getJson(route('hr.office.today', $this->gulfBranch->id))->assertOk();
        $this->actingAsStaff($hr)->patchJson(route('hr.office.plan.update', $this->gulfBranch->id), ['ops' => [$this->seat('seat-extra-1', $this->inBranch->id)]])->assertOk();

        $this->actingAsStaff($hr)->get(route('hr.office.index', ['company' => $this->oman->id]))->assertForbidden();
        $this->actingAsStaff($hr)->getJson(route('hr.office.today', $this->oman->id))->assertForbidden();
        $this->actingAsStaff($hr)->getJson(route('hr.office.plan.show', $this->oman->id))->assertForbidden();
        $this->actingAsStaff($hr)->patchJson(route('hr.office.plan.update', $this->oman->id), ['ops' => [$this->seat('seat-extra-1', $this->inOman->id)]])->assertForbidden();
        $this->assertFalse(OfficeLayout::query()->where('company_id', $this->oman->id)->exists());
    }

    public function test_company_hr_looks_after_the_company_and_its_branches(): void
    {
        $hr = User::factory()->role(Role::HumanResources)->create();
        HrAccessGrant::factory()->holder($hr)->company($this->gulf)->create();

        $this->actingAsStaff($hr)->patchJson(route('hr.office.plan.update', $this->gulf->id), ['ops' => [$this->seat('seat-extra-1', $this->inGulf->id)]])->assertOk();
        $this->actingAsStaff($hr)->patchJson(route('hr.office.plan.update', $this->gulfBranch->id), ['ops' => [$this->seat('seat-extra-1', $this->inBranch->id)]])->assertOk();
        $this->actingAsStaff($hr)->patchJson(route('hr.office.plan.update', $this->oman->id), ['ops' => [$this->seat('seat-extra-1', null)]])->assertForbidden();
    }

    public function test_a_viewer_reads_today_and_the_plan_of_their_sites_but_never_changes_a_plan(): void
    {
        $viewer = $this->countryHr('AE', viewer: true);

        $this->actingAsStaff($viewer)->get(route('hr.office.index', ['company' => $this->gulf->id]))
            ->assertOk()
            ->assertSee('id="office-today"', false)
            ->assertSee('data-can-edit="0"', false)
            ->assertDontSee('data-ol-mode="arrange"', false);
        $this->actingAsStaff($viewer)->getJson(route('hr.office.today', $this->gulf->id))->assertOk();
        $this->actingAsStaff($viewer)->getJson(route('hr.office.plan.show', $this->gulf->id))->assertOk();
        $this->actingAsStaff($viewer)->patchJson(route('hr.office.plan.update', $this->gulf->id), ['ops' => [$this->seat('seat-extra-1', null)]])->assertForbidden();
        $this->actingAsStaff($viewer)->getJson(route('hr.office.today', $this->oman->id))->assertForbidden();
        $this->assertSame(0, OfficeLayout::query()->count());
    }

    public function test_an_employee_sees_only_the_layout_of_their_own_unit_and_never_today(): void
    {
        $this->actingAsStaff($this->inGulf)->get(route('hr.office.index'))
            ->assertOk()
            ->assertSee('id="office-layout-workspace"', false)
            ->assertSee('data-can-edit="0"', false)
            ->assertSee(route('hr.office.plan.show', $this->gulf->id), false)
            ->assertDontSee('id="office-today"', false)
            ->assertDontSee('data-office-tab', false)
            ->assertDontSee('SAMPLE Gulf Abu Dhabi');

        $this->actingAsStaff($this->inGulf)->getJson(route('hr.office.plan.show', $this->gulf->id))->assertOk();
        $this->actingAsStaff($this->inGulf)->getJson(route('hr.office.today', $this->gulf->id))->assertForbidden();
        $this->actingAsStaff($this->inGulf)->getJson(route('hr.office.plan.show', $this->gulfBranch->id))->assertForbidden();
        $this->actingAsStaff($this->inGulf)->get(route('hr.office.index', ['company' => $this->oman->id]))->assertForbidden();
        $this->actingAsStaff($this->inGulf)->patchJson(route('hr.office.plan.update', $this->gulf->id), ['ops' => [$this->seat('seat-extra-1', $this->inGulf->id)]])->assertForbidden();
    }

    public function test_someone_with_no_unit_and_no_scope_gets_a_plain_note(): void
    {
        $unplaced = User::factory()->role(Role::Employee)->create();

        $this->actingAsStaff($unplaced)->get(route('hr.office.index'))
            ->assertOk()
            ->assertSee('There is no site to show.')
            ->assertDontSee('id="office-layout-workspace"', false);
    }

    public function test_an_administrator_opens_and_changes_every_site(): void
    {
        $admin = User::factory()->role(Role::Administrator)->create();

        $this->actingAsStaff($admin)->getJson(route('hr.office.today', $this->oman->id))->assertOk();
        $this->actingAsStaff($admin)->patchJson(route('hr.office.plan.update', $this->oman->id), ['ops' => [$this->seat('seat-extra-1', $this->inOman->id)]])->assertOk();
    }

    public function test_a_person_of_another_site_cannot_be_seated_and_an_unknown_site_is_not_found(): void
    {
        $hr = $this->countryHr('AE');

        $this->actingAsStaff($hr)->patchJson(route('hr.office.plan.update', $this->gulf->id), ['ops' => [$this->seat('seat-extra-1', $this->inOman->id)]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ops.0.item.user_id');
        $this->actingAsStaff($hr)->patchJson(route('hr.office.plan.update', $this->gulf->id), ['ops' => [$this->seat('seat-extra-1', $this->inBranch->id)]])
            ->assertUnprocessable();
        $this->assertSame(0, OfficeLayout::query()->count());

        $this->actingAsStaff($hr)->getJson(route('hr.office.plan.show', 999999))->assertNotFound();
        $this->actingAsStaff($hr)->patchJson(route('hr.office.plan.update', 999999), ['ops' => [$this->seat('seat-extra-1', null)]])->assertNotFound();
    }

    public function test_a_plan_saved_for_one_site_does_not_show_on_another(): void
    {
        $hr = User::factory()->role(Role::HumanResources)->create();

        $this->actingAsStaff($hr)->patchJson(route('hr.office.plan.update', $this->gulf->id), ['ops' => [
            ['op' => 'upsert', 'id' => 'room-only-gulf', 'item' => ['type' => 'room', 'x' => 600, 'y' => 600, 'w' => 200, 'h' => 100, 'label' => 'SAMPLE Gulf room', 'kind' => 'meeting']],
        ]])->assertOk();

        $gulf = $this->actingAsStaff($hr)->getJson(route('hr.office.plan.show', $this->gulf->id))->assertOk()->json();
        $oman = $this->actingAsStaff($hr)->getJson(route('hr.office.plan.show', $this->oman->id))->assertOk()->json();
        $this->assertSame(1, $gulf['version']);
        $this->assertContains('SAMPLE Gulf room', array_column($gulf['items'], 'label'));
        $this->assertSame(0, $oman['version']);
        $this->assertNotContains('SAMPLE Gulf room', array_column($oman['items'], 'label'));
        $this->assertSame([$this->inOman->id], array_column($oman['people'], 'id'), 'Only the people of the site can be seated on its plan.');

        $this->assertSame(1, app(OfficeFloor::class)->version($this->gulf->id));
    }

    public function test_a_new_site_starts_from_a_plan_for_its_headcount_with_everyone_seated_up_to_what_the_floor_holds(): void
    {
        foreach ([0, 5, 37, SiteFloor::capacity() + 40] as $headcount) {
            $items = SiteFloor::starterItems($headcount);
            $seats = array_filter($items, fn (array $item): bool => $item['type'] === 'seat');

            $this->assertGreaterThanOrEqual(min($headcount, SiteFloor::capacity()), count($seats), "Headcount {$headcount}");
            $this->assertLessThanOrEqual(SiteFloor::capacity(), count($seats));
            $this->assertLessThanOrEqual(OfficeFloor::MAX_ITEMS, count($items));
            $this->assertSame(count($items), count(array_unique(array_column($items, 'id'))));
            foreach ($items as $item) {
                $this->assertSame($item, OfficeFloor::item($item), 'Every starter item is already in its stored shape: '.$item['id']);
                $this->assertMatchesRegularExpression('/^[a-z0-9-]{4,32}$/', $item['id']);
                $this->assertLessThanOrEqual(OfficeFloor::WIDTH, $item['x'] + $item['w'], $item['id']);
                $this->assertLessThanOrEqual(OfficeFloor::HEIGHT, $item['y'] + $item['h'], $item['id']);
            }
        }

        foreach (range(1, 6) as $n) {
            $this->staffIn($this->oman, 'SAMPLE Oman extra '.$n);
        }
        $plan = app(SiteFloor::class)->forSite($this->oman);
        $seated = array_filter(array_column($plan['items'], 'user_id'));
        $this->assertCount(7, $seated, 'Everyone at a small site has a seat on the starter plan.');
    }

    public function test_everyone_finds_the_page(): void
    {
        $this->assertContains('hr.office.index', array_column(app(HrPages::class)->for($this->inGulf), 'route'), 'Everyone finds the page.');
    }
}
