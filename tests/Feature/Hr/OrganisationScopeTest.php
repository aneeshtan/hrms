<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\ChecklistKind;
use App\Models\EmployeeDependant;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\EmployeeTask;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrCostCentre;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The Organisation page, the staff file and checklists for HR over the group, a country, and a manager who only reads. */
class OrganisationScopeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $gulfBranch;

    private HrCompany $oman;

    private User $groupHr;

    private User $gulfHr;

    private User $omanManager;

    private User $inGulf;

    private User $inOman;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-04-14 06:00:00', 'UTC'));

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->gulfBranch = HrCompany::factory()->branchOf($this->gulf)->create(['name' => 'SAMPLE Gulf Abu Dhabi']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);

        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        $this->gulfHr = $this->staffIn($this->gulf, Role::HumanResources, 'Aisha Gulf');
        HrAccessGrant::factory()->holder($this->gulfHr)->country('AE')->create();
        $this->omanManager = User::factory()->role(Role::Manager)->create(['name' => 'Omar Manager']);
        HrAccessGrant::factory()->holder($this->omanManager)->country('OM')->viewer()->create();

        $this->inGulf = $this->staffIn($this->gulf, Role::Employee, 'Sami Gulf');
        $this->inOman = $this->staffIn($this->oman, Role::Employee, 'Rami Oman');
    }

    private function staffIn(HrCompany $company, Role $role, string $name): User
    {
        $user = User::factory()->role($role)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id]);

        return $user;
    }

    /** @return array<string, mixed> */
    private function companyInput(array $changes = []): array
    {
        return ['name' => 'SAMPLE New', 'kind' => 'company', 'country' => 'AE', 'currency' => 'USD', 'work_pattern' => 'mon_fri', 'leave_counting' => 'working', 'status' => 'confirmed', ...$changes];
    }

    public function test_group_hr_sees_every_company_as_a_tree_by_country_with_active_headcounts(): void
    {
        $gone = User::factory()->role(Role::Employee)->create(['is_active' => false]);
        EmployeeProfile::query()->create(['user_id' => $gone->id, 'company_id' => $this->gulf->id]);

        $this->actingAsStaff($this->groupHr)->get(route('hr.organisation.index'))->assertOk()
            ->assertSee('Companies and branches (3)')
            ->assertSeeInOrder(['AE · 2 companies and branches · 2 people', 'SAMPLE Gulf', 'SAMPLE Gulf Abu Dhabi', 'OM · 1 company or branch · 1 person', 'SAMPLE Oman'])
            ->assertSee('HR access');
    }

    public function test_the_organisation_page_does_not_query_per_company(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAsStaff($this->groupHr)->get(route('hr.organisation.index'))->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $queries();
        $few = $queries();

        foreach (range(1, 15) as $number) {
            $company = HrCompany::factory()->create(['country' => $number % 2 === 0 ? 'IN' : 'SA']);
            HrCompany::factory()->branchOf($company)->create();
            $this->staffIn($company, Role::Employee, 'SAMPLE Person '.$number);
        }

        // The first request after a change reads the grants again; the next one is the like-for-like count.
        $queries();
        $this->assertSame($few, $queries());
    }

    public function test_country_hr_sees_and_changes_only_the_companies_of_their_country(): void
    {
        $this->actingAsStaff($this->gulfHr)->get(route('hr.organisation.index'))->assertOk()
            ->assertSee('Companies and branches (2)')->assertSee('SAMPLE Gulf Abu Dhabi')->assertDontSee('SAMPLE Oman')
            ->assertDontSee('HR access (')->assertDontSee('Add a grade');
        $this->actingAsStaff($this->gulfHr)->get(route('hr.organisation.index', ['company' => $this->oman->id]))->assertOk()->assertDontSee('Change SAMPLE Oman');

        // A new top-level company is for group HR; a branch under their own company is theirs to add.
        $this->actingAsStaff($this->gulfHr)->post(route('hr.organisation.companies.store'), $this->companyInput())->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.organisation.companies.store'), $this->companyInput(['name' => 'SAMPLE Sharjah', 'kind' => 'branch', 'parent_id' => $this->gulf->id]))
            ->assertSessionHas('hr_status', 'SAMPLE Sharjah is added.');
        $this->actingAsStaff($this->gulfHr)->post(route('hr.organisation.companies.store'), $this->companyInput(['kind' => 'branch', 'parent_id' => $this->oman->id, 'country' => 'OM']))->assertForbidden();

        $this->actingAsStaff($this->gulfHr)->put(route('hr.organisation.companies.update', $this->oman), $this->companyInput(['country' => 'OM']))->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.organisation.companies.update', $this->gulf), $this->companyInput(['name' => 'SAMPLE Gulf', 'country' => 'OM']))
            ->assertSessionHas('hr_error', 'That would put SAMPLE Gulf outside the companies you look after. Ask HR for the whole group.');
        $this->assertSame('AE', $this->gulf->fresh()->country);
        $this->actingAsStaff($this->gulfHr)->put(route('hr.organisation.companies.update', $this->gulf), $this->companyInput(['name' => 'SAMPLE Gulf', 'city' => 'Dubai']))->assertSessionHas('hr_status');

        // Grades and whole-group cost centres are group settings.
        $this->actingAsStaff($this->gulfHr)->post(route('hr.organisation.grades.standard'))->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.organisation.grades.store'), ['code' => 'A', 'name' => 'A', 'notice_months' => 1])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.organisation.cost-centres.store'), ['code' => 'OPS', 'name' => 'Operations'])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.organisation.cost-centres.store'), ['code' => 'OPS', 'name' => 'Operations', 'company_id' => $this->oman->id])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.organisation.cost-centres.store'), ['code' => 'OPS', 'name' => 'Gulf operations', 'company_id' => $this->gulf->id])->assertSessionHas('hr_status');
        $omanCentre = HrCostCentre::factory()->create(['code' => 'OMX', 'company_id' => $this->oman->id]);
        $this->actingAsStaff($this->gulfHr)->put(route('hr.organisation.cost-centres.update', $omanCentre), ['code' => 'OMX', 'name' => 'Taken'])->assertForbidden();

        $this->actingAsStaff($this->gulfHr)->get(route('hr.organisation.index'))->assertSee('Gulf operations')->assertDontSee('OMX');

        // Group HR keeps doing all of it.
        $this->actingAsStaff($this->groupHr)->post(route('hr.organisation.companies.store'), $this->companyInput(['name' => 'SAMPLE Qatar', 'country' => 'QA']))->assertSessionHas('hr_status');
        $this->actingAsStaff($this->groupHr)->post(route('hr.organisation.grades.standard'))->assertSessionHas('hr_status');
    }

    public function test_country_hr_keeps_the_files_of_their_own_people_and_cannot_move_them_abroad(): void
    {
        $place = fn (User $actor, User $member, array $data) => $this->actingAsStaff($actor)->put(route('hr.people.file.organisation', $member), ['employment_type' => 'employee', ...$data]);

        $this->actingAsStaff($this->gulfHr)->get(route('hr.people.file', $this->inGulf))->assertOk()->assertSee('Change Sami Gulf');
        $this->actingAsStaff($this->gulfHr)->get(route('hr.people.file', $this->inOman))->assertForbidden();

        $place($this->gulfHr, $this->inOman, ['company_id' => $this->oman->id])->assertForbidden();
        $place($this->gulfHr, $this->inGulf, ['company_id' => $this->oman->id])->assertForbidden();
        $this->assertSame($this->gulf->id, $this->inGulf->employeeProfile()->value('company_id'));
        $place($this->gulfHr, $this->inGulf, ['company_id' => null])->assertForbidden();
        $place($this->gulfHr, $this->inGulf, ['company_id' => $this->gulfBranch->id, 'designation' => 'Driver'])->assertSessionHas('hr_status');
        $this->assertSame($this->gulfBranch->id, $this->inGulf->employeeProfile()->value('company_id'));

        $this->actingAsStaff($this->gulfHr)->put(route('hr.people.file.personal', $this->inOman), ['gender' => 'male'])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.people.file.personal', $this->inGulf), ['gender' => 'male'])->assertSessionHas('hr_status');

        // Pay and bank need a grant that opens pay, on top of looking after the person.
        $pay = ['effective_on' => '2027-04-01', 'currency' => 'USD', 'basic' => 1000, 'reason' => 'Joining'];
        $this->actingAsStaff($this->gulfHr)->post(route('hr.people.pay.store', $this->inGulf), $pay)->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.people.file.bank', $this->inGulf), ['bank_name' => 'SAMPLE Bank'])->assertForbidden();
        HrAccessGrant::factory()->holder($this->gulfHr)->country('AE')->seesPay()->create();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.people.pay.store', $this->inGulf), $pay)->assertSessionHas('hr_status');
        $this->actingAsStaff($this->gulfHr)->post(route('hr.people.pay.store', $this->inOman), $pay)->assertForbidden();
        $this->assertSame(1, EmployeePay::query()->count());

        // Dependants: the person and their HR only.
        $omanDependant = EmployeeDependant::query()->create(['user_id' => $this->inOman->id, 'name' => 'SAMPLE Child', 'relation' => 'child']);
        $dependant = ['name' => 'SAMPLE Spouse', 'relation' => 'spouse'];
        $this->actingAsStaff($this->gulfHr)->post(route('hr.people.dependants.store', $this->inOman), $dependant)->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.dependants.update', $omanDependant), $dependant)->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->delete(route('hr.dependants.destroy', $omanDependant))->assertForbidden();
        $this->actingAsStaff($this->inOman)->put(route('hr.dependants.update', $omanDependant), $dependant)->assertSessionHas('hr_status');
        $this->actingAsStaff($this->groupHr)->post(route('hr.people.dependants.store', $this->inOman), $dependant)->assertSessionHas('hr_status');
    }

    public function test_a_country_manager_reads_files_in_their_country_and_changes_nothing(): void
    {
        $this->actingAsStaff($this->omanManager)->get(route('hr.organisation.index'))->assertForbidden();
        $this->actingAsStaff($this->omanManager)->get(route('hr.people.file', $this->inOman))->assertOk()
            ->assertSee('Rami Oman')->assertDontSee('place in the organisation')->assertDontSee('id="pay"', false);
        $this->actingAsStaff($this->omanManager)->get(route('hr.people.file', $this->inGulf))->assertForbidden();
        $this->actingAsStaff($this->omanManager)->put(route('hr.people.file.organisation', $this->inOman), ['employment_type' => 'employee'])->assertForbidden();
        $this->actingAsStaff($this->omanManager)->put(route('hr.people.file.personal', $this->inOman), ['gender' => 'male'])->assertForbidden();
        $this->actingAsStaff($this->omanManager)->post(route('hr.people.dependants.store', $this->inOman), ['name' => 'SAMPLE', 'relation' => 'child'])->assertForbidden();
    }

    public function test_checklists_are_run_by_hr_for_the_person_and_templates_by_group_hr(): void
    {
        $this->actingAsStaff($this->gulfHr)->post(route('hr.checklists.start', [$this->inOman, 'onboarding']))->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.tasks.store', $this->inOman), ['kind' => 'onboarding', 'title' => 'SAMPLE step'])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.checklists.start', [$this->inGulf, 'onboarding']))->assertSessionHas('hr_status');
        $this->assertGreaterThan(0, $this->inGulf->employeeTasks()->count());

        $omanTask = $this->inOman->employeeTasks()->create(['kind' => ChecklistKind::Onboarding, 'title' => 'SAMPLE Oman step', 'due_on' => '2027-04-30', 'sort_order' => 0]);
        $this->actingAsStaff($this->gulfHr)->put(route('hr.tasks.update', $omanTask), ['action' => 'done'])->assertSessionHas('hr_error');
        $this->assertNull($omanTask->fresh()->done_at);
        $this->actingAsStaff($this->gulfHr)->put(route('hr.tasks.update', $omanTask), ['action' => 'assign', 'assignee_id' => $this->gulfHr->id])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->delete(route('hr.tasks.destroy', $omanTask))->assertForbidden();
        $this->assertTrue(EmployeeTask::query()->whereKey($omanTask->id)->exists());

        // The owner of a step ticks it off whoever their HR is.
        $omanTask->update(['assignee_id' => $this->gulfHr->id]);
        $this->actingAsStaff($this->gulfHr)->put(route('hr.tasks.update', $omanTask), ['action' => 'done'])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->groupHr)->delete(route('hr.tasks.destroy', $omanTask))->assertSessionHas('hr_status');

        $templates = ['onboarding' => 'SAMPLE first step', 'offboarding' => 'SAMPLE last step'];
        $this->actingAsStaff($this->gulfHr)->put(route('hr.checklists.templates'), $templates)->assertForbidden();
        $this->actingAsStaff($this->groupHr)->put(route('hr.checklists.templates'), $templates)->assertSessionHas('hr_status');
    }
}
