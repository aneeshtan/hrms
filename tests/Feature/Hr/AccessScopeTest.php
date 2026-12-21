<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Access\HrScopes;
use App\Hr\HrAccess;
use App\Hr\Org\Pay;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/** Whose people each HR person and country manager reaches: the group, a country, or a company with its branches. */
class AccessScopeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $gulfBranch;

    private HrCompany $oman;

    private User $inGulf;

    private User $inBranch;

    private User $inOman;

    private User $unplaced;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->gulfBranch = HrCompany::factory()->branchOf($this->gulf)->create(['name' => 'SAMPLE Gulf Abu Dhabi']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);

        $this->inGulf = $this->staffIn($this->gulf);
        $this->inBranch = $this->staffIn($this->gulfBranch);
        $this->inOman = $this->staffIn($this->oman);
        $this->unplaced = User::factory()->role(Role::Employee)->create();
    }

    private function staffIn(HrCompany $company, Role $role = Role::Employee): User
    {
        $user = User::factory()->role($role)->create();
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id]);

        return $user;
    }

    private function access(): HrAccess
    {
        return app(HrAccess::class);
    }

    public function test_hr_with_no_grant_looks_after_the_whole_group(): void
    {
        $hr = User::factory()->role(Role::HumanResources)->create();

        $this->assertTrue($hr->can(HrAccess::PERMISSION));
        $this->assertTrue($this->access()->managesGroup($hr));

        foreach ([$this->inGulf, $this->inBranch, $this->inOman, $this->unplaced] as $person) {
            $this->assertTrue($this->access()->managesPerson($hr, $person));
            $this->assertTrue(app(Pay::class)->canSee($hr, $person));
        }
    }

    public function test_country_hr_looks_after_every_company_and_branch_of_the_country_only(): void
    {
        $hr = User::factory()->role(Role::HumanResources)->create();
        HrAccessGrant::factory()->holder($hr)->country('ae')->create();

        $this->assertTrue($hr->can(HrAccess::PERMISSION));
        $this->assertFalse($this->access()->managesGroup($hr));
        $this->assertTrue($this->access()->managesPerson($hr, $this->inGulf));
        $this->assertTrue($this->access()->managesPerson($hr, $this->inBranch));
        $this->assertFalse($this->access()->managesPerson($hr, $this->inOman));
        $this->assertFalse($this->access()->managesPerson($hr, $this->unplaced));
        $this->assertFalse($this->access()->canRead($hr, $this->inOman));
        $this->assertTrue($this->access()->managesCompany($hr, $this->gulfBranch));
        $this->assertFalse($this->access()->managesCompany($hr, $this->oman));
        $this->assertFalse($this->access()->managesCompany($hr, null));

        $ids = $this->access()->managed($hr)->constrainUsers(User::query())->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$this->inGulf->id, $this->inBranch->id], $ids);
    }

    public function test_a_company_grant_takes_in_its_branches_and_a_branch_grant_only_the_branch(): void
    {
        $companyHr = User::factory()->role(Role::Employee)->create();
        HrAccessGrant::factory()->holder($companyHr)->company($this->gulf)->create();
        $branchHr = User::factory()->role(Role::Employee)->create();
        HrAccessGrant::factory()->holder($branchHr)->company($this->gulfBranch)->create();

        // A grant makes someone HR whatever their role.
        $this->assertTrue($companyHr->can(HrAccess::PERMISSION));
        $this->assertTrue($this->access()->managesPerson($companyHr, $this->inGulf));
        $this->assertTrue($this->access()->managesPerson($companyHr, $this->inBranch));
        $this->assertFalse($this->access()->managesPerson($branchHr, $this->inGulf));
        $this->assertTrue($this->access()->managesPerson($branchHr, $this->inBranch));
    }

    public function test_pay_is_open_only_where_a_grant_says_so(): void
    {
        $hr = User::factory()->role(Role::HumanResources)->create();
        HrAccessGrant::factory()->holder($hr)->country('AE')->create();
        HrAccessGrant::factory()->holder($hr)->company($this->gulfBranch)->seesPay()->create();

        $this->assertFalse(app(Pay::class)->canSee($hr, $this->inGulf));
        $this->assertTrue(app(Pay::class)->canSee($hr, $this->inBranch));
        $this->assertTrue(app(Pay::class)->canSee($this->inGulf, $this->inGulf));
    }

    public function test_a_country_manager_reads_their_country_without_doing_hr_work(): void
    {
        $manager = User::factory()->role(Role::Manager)->create();
        HrAccessGrant::factory()->holder($manager)->country('OM')->viewer()->create();

        $this->assertFalse($manager->can(HrAccess::PERMISSION));
        $this->assertTrue($this->access()->isViewer($manager));
        $this->assertTrue($this->access()->canRead($manager, $this->inOman));
        $this->assertFalse($this->access()->canRead($manager, $this->inGulf));
        $this->assertFalse($this->access()->managesPerson($manager, $this->inOman));
        $this->assertFalse(app(Pay::class)->canSee($manager, $this->inOman));
    }

    public function test_hr_matters_go_to_the_hr_people_who_look_after_the_person(): void
    {
        $groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        $gulfHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Aisha Gulf']);
        HrAccessGrant::factory()->holder($gulfHr)->country('AE')->create();
        $omanHr = User::factory()->role(Role::Employee)->create(['name' => 'Omar Oman']);
        HrAccessGrant::factory()->holder($omanHr)->company($this->oman)->create();
        User::factory()->role(Role::Administrator)->create();

        $names = fn (?User $about) => $this->access()->hrPeople(about: $about)->pluck('name')->all();

        $this->assertSame(['Aisha Gulf', 'Gina Group'], $names($this->inBranch));
        $this->assertSame(['Gina Group', 'Omar Oman'], $names($this->inOman));
        $this->assertSame(['Gina Group'], $names($this->unplaced));
        $this->assertSame(['Aisha Gulf', 'Gina Group', 'Omar Oman'], $names(null));

        $this->inOman->employeeProfile->update(['hr_partner_id' => $omanHr->id]);
        app(HrScopes::class)->forget();
        $this->assertSame(['Omar Oman', 'Gina Group'], $names($this->inOman->fresh()));
    }

    public function test_a_grant_stops_working_when_the_account_is_disabled_and_changes_apply_at_once(): void
    {
        $hr = User::factory()->role(Role::Employee)->create();
        $grant = HrAccessGrant::factory()->holder($hr)->country('AE')->create();
        $this->assertTrue($this->access()->managesPerson($hr, $this->inGulf));

        // A new company in the country is covered without touching the grant.
        $sharjah = HrCompany::factory()->create(['country' => 'AE']);
        $this->assertTrue($this->access()->managesPerson($hr, $this->staffIn($sharjah)));

        $grant->delete();
        $this->assertFalse($this->access()->manages($hr));

        $disabled = User::factory()->role(Role::HumanResources)->create(['is_active' => false]);
        $this->assertFalse($this->access()->manages($disabled));
    }
}
