<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Feature\Edition\HrEditionTest;
use Tests\TestCase;

/**
 * The org chart: HR and viewers see their part of the group, a manager their reporting tree, an employee their own
 * line up and their peers; levels are read one at a time and a search opens the branch a person is in.
 */
class OrgChartTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $gulfBranch;

    private HrCompany $oman;

    private User $chief;

    private User $gulfLead;

    private User $omanLead;

    private User $seller;

    private User $peer;

    private User $junior;

    private User $omanSeller;

    private User $groupHr;

    private User $gulfHr;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->gulfBranch = HrCompany::factory()->branchOf($this->gulf)->create(['name' => 'SAMPLE Gulf Abu Dhabi']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);

        $this->chief = $this->person('Carla Chief', $this->gulf, null, 'Chief executive');
        $this->gulfLead = $this->person('Gary Lead', $this->gulf, $this->chief, 'Sales manager');
        $this->omanLead = $this->person('Omar Lead', $this->oman, $this->chief, 'Country manager');
        $this->seller = $this->person('Sara Seller', $this->gulfBranch, $this->gulfLead, 'Account executive');
        $this->peer = $this->person('Paul Peer', $this->gulf, $this->gulfLead, 'Account executive');
        $this->junior = $this->person('June Junior', $this->gulfBranch, $this->seller, 'Sales trainee');
        $this->person('Pia Under Peer', $this->gulf, $this->peer, 'Sales trainee');
        $this->omanSeller = $this->person('Rami Oman', $this->oman, $this->omanLead, 'Account executive');

        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        $this->gulfHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Aisha Gulf HR']);
        HrAccessGrant::factory()->holder($this->gulfHr)->country('AE')->create();
    }

    private function person(string $name, HrCompany $company, ?User $manager, string $title): User
    {
        $user = User::factory()->role(Role::Employee)->create(['name' => $name, 'reports_to_id' => $manager?->id]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'designation' => $title]);

        return $user;
    }

    /** @return list<string> */
    private function names(User $viewer, ?User $parent = null, array $query = []): array
    {
        return collect($this->actingAsStaff($viewer)->getJson(route('hr.org-chart.nodes', [...$query, 'parent' => $parent?->id]))->assertOk()->json('nodes'))
            ->pluck('name')->all();
    }

    public function test_group_hr_opens_the_chart_one_level_at_a_time_with_titles_companies_and_counts(): void
    {
        $this->actingAsStaff($this->groupHr)->get(route('hr.org-chart.index'))->assertOk()
            ->assertSee('Carla Chief')->assertSee('Chief executive · SAMPLE Gulf')
            ->assertSee('2 direct · 7 in all')
            ->assertDontSee('Sara Seller');

        $level = $this->actingAsStaff($this->groupHr)->getJson(route('hr.org-chart.nodes', ['parent' => $this->gulfLead->id]))->assertOk()->json('nodes');

        $this->assertSame(['Paul Peer', 'Sara Seller'], array_column($level, 'name'));
        $this->assertSame(['id', 'name', 'title', 'company', 'direct', 'total', 'opens', 'file'], array_keys($level[0]));
        $this->assertSame(1, $level[1]['direct']);
        $this->assertSame('SAMPLE Gulf Abu Dhabi', $level[1]['company']);
    }

    public function test_the_chart_never_carries_pay(): void
    {
        EmployeePay::query()->create(['user_id' => $this->chief->id, 'effective_on' => '2026-01-01', 'currency' => 'USD', 'basic' => '98765.00', 'housing' => '0', 'transport' => '0', 'other' => '0', 'reason' => 'Joining']);

        $this->actingAsStaff($this->groupHr)->get(route('hr.org-chart.index'))->assertOk()->assertDontSee('98,765')->assertDontSee('98765');
        $this->actingAsStaff($this->groupHr)->getJson(route('hr.org-chart.find', ['q' => 'Carla']))->assertOk()->assertDontSee('98765');
    }

    public function test_a_company_filter_narrows_the_chart_to_the_company_and_its_branches(): void
    {
        $top = $this->names($this->groupHr, null, ['company' => $this->gulf->id]);
        $this->assertSame(['Carla Chief'], $top);
        $this->assertSame(['Gary Lead'], $this->names($this->groupHr, $this->chief, ['company' => $this->gulf->id]));

        // A branch on its own: the people there start their own lines at the top.
        $this->assertSame(['Sara Seller'], $this->names($this->groupHr, null, ['company' => $this->gulfBranch->id]));
    }

    public function test_country_hr_sees_their_country_and_cannot_read_another(): void
    {
        // HR who sit in no company see themselves at the top too: their own line.
        $this->assertSame(['Carla Chief', 'Aisha Gulf HR'], $this->names($this->gulfHr));
        $this->assertSame(['Gary Lead'], $this->names($this->gulfHr, $this->chief));
        $this->assertSame([], $this->names($this->gulfHr, $this->omanLead));

        $this->actingAsStaff($this->gulfHr)->getJson(route('hr.org-chart.find', ['q' => 'Rami']))->assertOk()->assertJsonPath('matches', []);

        // A company outside their scope is ignored, not obeyed.
        $this->assertSame(['Carla Chief', 'Aisha Gulf HR'], $this->names($this->gulfHr, null, ['company' => $this->oman->id]));
        $this->actingAsStaff($this->gulfHr)->get(route('hr.org-chart.index'))->assertOk()->assertDontSee('SAMPLE Oman (OM)');
    }

    public function test_a_viewer_reads_their_part_of_the_group(): void
    {
        $viewer = User::factory()->role(Role::Manager)->create(['name' => 'Vera Viewer']);
        HrAccessGrant::factory()->holder($viewer)->country('OM')->viewer()->create();

        $this->assertSame(['Omar Lead', 'Vera Viewer'], $this->names($viewer));
        $this->assertSame(['Rami Oman'], $this->names($viewer, $this->omanLead));
        $this->assertSame([], $this->names($viewer, $this->gulfLead));
    }

    public function test_an_employee_sees_their_line_up_to_the_top_and_their_peers_but_not_their_peers_teams(): void
    {
        $this->actingAsStaff($this->peer)->get(route('hr.org-chart.index'))->assertOk()
            ->assertSee('Your own line')->assertSee('Carla Chief')->assertDontSee('Company or branch');

        $this->assertSame(['Carla Chief'], $this->names($this->peer));
        $this->assertSame(['Gary Lead'], $this->names($this->peer, $this->chief));
        $this->assertSame(['Paul Peer', 'Sara Seller'], $this->names($this->peer, $this->gulfLead));
        $this->assertSame(['Pia Under Peer'], $this->names($this->peer, $this->peer));
        $this->assertSame([], $this->names($this->peer, $this->seller));
        $this->assertSame([], $this->names($this->peer, $this->omanLead));

        $this->actingAsStaff($this->peer)->getJson(route('hr.org-chart.find', ['q' => 'June']))->assertOk()->assertJsonPath('matches', []);
    }

    public function test_a_manager_sees_their_whole_reporting_tree_and_files_only_where_they_may_read(): void
    {
        $this->assertSame(['Paul Peer', 'Sara Seller'], $this->names($this->gulfLead, $this->gulfLead));
        $this->assertSame(['June Junior'], $this->names($this->gulfLead, $this->seller));
        $this->assertSame([], $this->names($this->gulfLead, $this->omanLead));

        $level = collect($this->actingAsStaff($this->gulfLead)->getJson(route('hr.org-chart.nodes', ['parent' => $this->gulfLead->id]))->json('nodes'))->keyBy('name');
        $this->assertSame(route('hr.people.file', $this->seller->id), $level['Sara Seller']['file']);

        $top = collect($this->actingAsStaff($this->gulfLead)->getJson(route('hr.org-chart.nodes', ['parent' => $this->chief->id]))->json('nodes'))->keyBy('name');
        $this->assertSame(route('hr.people.file', $this->gulfLead->id), $top['Gary Lead']['file']);
        $this->assertNull(collect($this->actingAsStaff($this->gulfLead)->getJson(route('hr.org-chart.nodes'))->json('nodes'))->firstWhere('name', 'Carla Chief')['file']);
    }

    public function test_a_search_returns_the_line_down_to_the_person(): void
    {
        $this->actingAsStaff($this->groupHr)->getJson(route('hr.org-chart.find', ['q' => 'june']))->assertOk()
            ->assertJsonPath('matches.0.name', 'June Junior')
            ->assertJsonPath('matches.0.path', [$this->chief->id, $this->gulfLead->id, $this->seller->id]);

        $this->actingAsStaff($this->groupHr)->getJson(route('hr.org-chart.find', ['q' => 'j']))->assertOk()->assertJsonPath('matches', []);
    }

    public function test_reporting_lines_that_loop_still_show_everyone_once(): void
    {
        $this->chief->forceFill(['reports_to_id' => $this->junior->id])->save();

        $this->assertSame(['Carla Chief', 'Aisha Gulf HR', 'Gina Group'], $this->names($this->groupHr));
        $this->assertSame(['Gary Lead', 'Omar Lead'], $this->names($this->groupHr, $this->chief));
        $this->assertSame([], $this->names($this->groupHr, $this->junior));
        $this->actingAsStaff($this->groupHr)->getJson(route('hr.org-chart.find', ['q' => 'Rami']))->assertOk()->assertJsonCount(1, 'matches');
    }

    public function test_disabled_people_are_left_out(): void
    {
        $this->peer->forceFill(['is_active' => false])->save();

        $this->assertSame(['Sara Seller'], $this->names($this->groupHr, $this->gulfLead));
    }

    public function test_everyone_finds_the_org_chart(): void
    {
        config(['hr.brand' => HrEditionTest::acmeBrand()]);

        $this->actingAsStaff($this->junior)->get(route('hr.org-chart.index'))->assertOk()->assertSee('Org chart')->assertSee('June Junior');
        $this->actingAsStaff($this->junior)->get(route('hr.index'))->assertOk()->assertSee(route('hr.org-chart.index'), false);
    }
}
