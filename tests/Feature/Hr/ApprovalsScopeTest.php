<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Approvals\ApprovalSettings;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrApprovalDelegation;
use App\Models\HrCompany;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * The Approvals page in a group of several companies: HR of a company sees and changes that company's approval
 * settings only, never another company's nor the group default, and sees, names and ends the delegations of their
 * own people only. Staff without Manage HR do not open the page; everyone names their own delegate.
 */
class ApprovalsScopeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $oman;

    private User $groupHr;

    private User $gulfHr;

    private User $inGulf;

    private User $inOman;

    private User $colleague;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-02-01 06:00:00', 'UTC'));

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);
        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        $this->gulfHr = User::factory()->role(Role::Employee)->create(['name' => 'Cyrus Company']);
        HrAccessGrant::factory()->holder($this->gulfHr)->company($this->gulf)->create();
        $this->inGulf = $this->staffIn($this->gulf, 'Sami Gulf');
        $this->inOman = $this->staffIn($this->oman, 'Omar Oman');
        $this->colleague = User::factory()->role(Role::Employee)->create(['name' => 'Cleo Colleague']);
    }

    private function staffIn(HrCompany $company, string $name): User
    {
        $user = User::factory()->role(Role::Employee)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id]);

        return $user;
    }

    public function test_company_hr_changes_only_their_own_companys_settings(): void
    {
        $escalation = ['remind_after' => 2, 'escalate_after' => 4, 'target' => ApprovalSettings::HR];

        $this->actingAsStaff($this->gulfHr)->get(route('hr.leave-rules.approvals'))->assertOk()->assertSee('Settings for SAMPLE Gulf')->assertDontSee('SAMPLE Oman');
        $this->actingAsStaff($this->gulfHr)->get(route('hr.leave-rules.approvals', ['company' => $this->oman->id]))->assertForbidden();

        $this->actingAsStaff($this->gulfHr)->put(route('hr.leave-rules.approvals.save', 'escalation'), ['company_id' => $this->oman->id, ...$escalation])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.leave-rules.approvals.save', 'escalation'), $escalation)->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.leave-rules.approvals.save', 'leave'), ['steps' => [['type' => ApprovalSettings::HR]]])->assertForbidden();
        $this->assertNull(app(ApprovalSettings::class)->escalation($this->inOman));

        $this->actingAsStaff($this->gulfHr)->put(route('hr.leave-rules.approvals.save', 'escalation'), ['company_id' => $this->gulf->id, ...$escalation])->assertSessionHas('hr_status');
        $this->assertSame(4, app(ApprovalSettings::class)->escalation($this->inGulf)['escalate_after']);
        $this->assertNull(app(ApprovalSettings::class)->escalation($this->inOman));

        $this->actingAsStaff($this->groupHr)->put(route('hr.leave-rules.approvals.save', 'escalation'), ['remind_after' => 5, 'target' => ApprovalSettings::HR])->assertSessionHas('hr_status');
        $this->assertSame(5, app(ApprovalSettings::class)->escalation($this->inOman)['remind_after']);
        $this->assertSame(2, app(ApprovalSettings::class)->escalation($this->inGulf)['remind_after'], 'A company keeps its own setting over the group default.');
    }

    public function test_staff_without_manage_hr_do_not_open_the_page(): void
    {
        $this->actingAsStaff($this->colleague)->get(route('hr.leave-rules.approvals'))->assertForbidden();
        $this->actingAsStaff($this->colleague)->put(route('hr.leave-rules.approvals.save', 'leave'), ['steps' => []])->assertForbidden();
    }

    public function test_company_hr_sees_names_and_ends_the_delegations_of_their_own_people_only(): void
    {
        $gulfDelegation = HrApprovalDelegation::factory()->from($this->inGulf)->to($this->colleague)->create();
        $omanDelegation = HrApprovalDelegation::factory()->from($this->inOman)->to($this->colleague)->create();

        $this->actingAsStaff($this->gulfHr)->get(route('hr.leave-rules.approvals'))->assertOk()
            ->assertSee('Delegations (1)')->assertSee('Sami Gulf')->assertDontSee('Omar Oman');

        $this->actingAsStaff($this->gulfHr)->delete(route('hr.delegations.end', $omanDelegation))->assertForbidden();
        $this->assertNull($omanDelegation->fresh()->ended_at);
        $this->actingAsStaff($this->gulfHr)->delete(route('hr.delegations.end', $gulfDelegation), ['from' => 'approvals'])->assertSessionHas('hr_status');

        $name = fn (User $away) => $this->actingAsStaff($this->gulfHr)->post(route('hr.delegations.store'), [
            'delegator_id' => $away->id, 'delegate_id' => $this->colleague->id, 'starts_on' => '2027-02-10', 'ends_on' => '2027-02-12', 'from' => 'approvals',
        ]);
        $name($this->inOman)->assertForbidden();
        $name($this->inGulf)->assertSessionHas('hr_status');
        $this->assertSame(1, HrApprovalDelegation::query()->where('delegator_id', $this->inGulf->id)->whereNull('ended_at')->count());

        // Anyone names their own delegate, but never one for a colleague.
        $this->actingAsStaff($this->colleague)->post(route('hr.delegations.store'), ['delegator_id' => $this->inOman->id, 'delegate_id' => $this->inGulf->id, 'starts_on' => '2027-02-10', 'ends_on' => '2027-02-12'])->assertForbidden();
    }
}
