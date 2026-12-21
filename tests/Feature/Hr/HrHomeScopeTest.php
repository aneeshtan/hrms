<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\DocumentKind;
use App\Hr\HrOverview;
use App\Hr\LeaveDesk;
use App\Models\Department;
use App\Models\EmployeeDocument;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrLetter;
use App\Models\LeaveAdjustment;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * HR Centre for a group of companies: HR sees and keeps only the people they look after, one person's records at a
 * time; everyone sees who is away among the people they work with, not the whole group.
 */
class HrHomeScopeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $oman;

    private User $groupHr;

    private User $gulfHr;

    private User $inGulf;

    private User $inOman;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));
        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);
        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gwen Group']);
        $this->gulfHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hadi Gulf HR']);
        HrAccessGrant::factory()->holder($this->gulfHr)->country('AE')->create();
        EmployeeProfile::query()->create(['user_id' => $this->gulfHr->id, 'company_id' => $this->gulf->id]);

        $this->inGulf = $this->staffIn($this->gulf, 'Gita Gulf');
        $this->inOman = $this->staffIn($this->oman, 'Omar Oman');

        foreach ([$this->inGulf, $this->inOman] as $person) {
            EmployeeDocument::factory()->create(['user_id' => $person->id, 'kind' => DocumentKind::Visa, 'number' => 'V-'.$person->id, 'expires_on' => '2027-02-20']);
            LeaveRequest::factory()->create(['user_id' => $person->id, 'starts_on' => '2027-02-08', 'ends_on' => '2027-02-08']);
            HrLetter::factory()->create(['user_id' => $person->id, 'addressed_to' => 'SAMPLE Bank for '.$person->name]);
        }
    }

    private function staffIn(HrCompany $company, string $name, ?Department $department = null): User
    {
        $user = User::factory()->role(Role::Employee)->create(['name' => $name, 'department_id' => $department?->id]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id]);

        return $user;
    }

    public function test_group_hr_sees_what_needs_attention_across_the_group_as_before(): void
    {
        $page = $this->actingAsStaff($this->groupHr)->get(route('hr.index'))->assertOk()
            ->assertSee('Needs HR attention (2)')
            ->assertSee('Headcount 4')
            ->assertSee('Waiting for your decision (2)')
            ->assertSee('Letters to issue (2)')
            ->assertDontSee('Save allowances');
        $this->actingAsStaff($this->groupHr)->get(route('hr.leave-rules.index'))->assertOk()
            ->assertDontSee('only HR for the whole group changes them')->assertSee('Save allowances')->assertSee('Save checklists');

        $this->assertSame(['Gita Gulf', 'Omar Oman'], collect($page->viewData('attention'))->pluck('who')->sort()->values()->all());
        $this->assertNull($page->viewData('person'), 'Nobody\'s records are loaded until HR opens one person.');
        $this->assertSame(4, app(HrOverview::class)->waitingCount($this->groupHr));
    }

    public function test_country_hr_sees_only_their_people_on_hr_centre(): void
    {
        $page = $this->actingAsStaff($this->gulfHr)->get(route('hr.index'))->assertOk()
            ->assertSee('Needs HR attention (1)')
            ->assertSee('Headcount 2')
            ->assertSee('Waiting for your decision (1)')
            ->assertSee('Letters to issue (1)')
            ->assertSee('SAMPLE Bank for Gita Gulf')
            ->assertDontSee('SAMPLE Bank for Omar Oman')
            ->assertDontSee('Save allowances');
        $this->actingAsStaff($this->gulfHr)->get(route('hr.leave-rules.index'))->assertOk()
            ->assertDontSee('Save allowances')->assertSee('only HR for the whole group changes them');

        $this->assertSame(['Gita Gulf'], collect($page->viewData('attention'))->pluck('who')->all());
        $this->assertSame(['Gita Gulf'], $page->viewData('toDecide')->pluck('user.name')->all());
        $this->assertSame(2, app(HrOverview::class)->waitingCount($this->gulfHr), 'One leave request and one letter.');

        $behalf = LeaveRequest::factory()->create(['user_id' => $this->inOman->id, 'requested_by' => $this->groupHr->id, 'starts_on' => '2027-02-15', 'ends_on' => '2027-02-15']);
        $this->assertNotContains($behalf->id, app(HrOverview::class)->for($this->gulfHr)['behalf']['sent']->pluck('id')->all());
        $this->assertContains($behalf->id, app(HrOverview::class)->for($this->groupHr)['behalf']['sent']->pluck('id')->all());
    }

    public function test_hr_opens_one_person_inside_their_scope_and_is_refused_outside_it(): void
    {
        $this->actingAsStaff($this->gulfHr)->get(route('hr.index', ['person' => $this->inGulf->id]))->assertOk()
            ->assertSee('Gita Gulf: employee file and documents')
            ->assertSee('V-'.$this->inGulf->id)
            ->assertSee('data-person-picker', false);
        $this->actingAsStaff($this->gulfHr)->get(route('hr.index', ['person' => $this->inOman->id]))->assertForbidden();
        $this->actingAsStaff($this->groupHr)->get(route('hr.index', ['person' => $this->inOman->id]))->assertOk()->assertSee('V-'.$this->inOman->id);

        // Someone without HR work asking for a person simply gets their own page.
        $this->actingAsStaff($this->inGulf)->get(route('hr.index', ['person' => $this->inOman->id]))->assertOk()->assertDontSee('V-'.$this->inOman->id);
    }

    public function test_every_change_to_a_persons_records_is_refused_outside_the_scope(): void
    {
        $omanDocument = EmployeeDocument::query()->where('user_id', $this->inOman->id)->sole();
        $omanAdjustment = LeaveAdjustment::factory()->create(['user_id' => $this->inOman->id, 'status' => LeaveAdjustment::APPROVED]);
        $as = $this->actingAsStaff($this->gulfHr);

        $as->put(route('hr.people.update', $this->inOman), ['employee_no' => 'X-1'])->assertForbidden();
        $as->post(route('hr.documents.store', $this->inOman), ['kind' => 'passport'])->assertForbidden();
        $as->delete(route('hr.documents.destroy', $omanDocument))->assertForbidden();
        $as->post(route('hr.adjustments.store', $this->inOman), ['year' => 2027, 'days' => 2, 'note' => 'Correction'])->assertForbidden();
        $as->delete(route('hr.adjustments.destroy', $omanAdjustment))->assertForbidden();
        $this->assertNull(EmployeeProfile::query()->where('user_id', $this->inOman->id)->value('employee_no'));
        $this->assertNotNull($omanDocument->fresh());
        $this->assertNotNull($omanAdjustment->fresh());

        // Inside the scope the same changes go through, and lead back to the person.
        $as->put(route('hr.people.update', $this->inGulf), ['employee_no' => 'AE-7'])
            ->assertRedirect(route('hr.index', ['person' => $this->inGulf->id]).'#person-'.$this->inGulf->id);
        $this->assertSame('AE-7', EmployeeProfile::query()->where('user_id', $this->inGulf->id)->value('employee_no'));
        $as->post(route('hr.adjustments.store', $this->inGulf), ['year' => 2027, 'days' => 2, 'note' => 'Correction'])->assertSessionHas('hr_status');
        $as->delete(route('hr.documents.destroy', EmployeeDocument::query()->where('user_id', $this->inGulf->id)->sole()))->assertSessionHas('hr_status');
    }

    public function test_the_group_wide_allowances_and_carry_forward_are_for_group_hr_only(): void
    {
        $this->actingAsStaff($this->gulfHr)->put(route('hr.allowances.update'), ['annual' => 10, 'sick' => 5])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.leave.carry-forward'))->assertForbidden();
        $this->assertNotSame(10.0, app(LeaveDesk::class)->allowances()['annual']);

        $this->actingAsStaff($this->groupHr)->put(route('hr.allowances.update'), ['annual' => 22, 'sick' => 10, 'policy' => 1, 'carry_max' => 5])->assertSessionHas('hr_status');
        $this->assertSame(22.0, app(LeaveDesk::class)->allowances()['annual']);
        $this->actingAsStaff($this->groupHr)->post(route('hr.leave.carry-forward'))->assertSessionHas('hr_status');
    }

    public function test_who_is_away_shows_the_people_someone_works_with_not_the_whole_group(): void
    {
        $gulfColleague = $this->staffIn($this->gulf, 'Gail Gulf');
        $sales = Department::factory()->create(['name' => 'SAMPLE Sales']);
        $unplaced = User::factory()->role(Role::Employee)->create(['name' => 'Una Unplaced', 'department_id' => $sales->id]);
        $unplacedPeer = User::factory()->role(Role::Employee)->create(['name' => 'Pia Peer', 'department_id' => $sales->id]);
        $elsewhere = User::factory()->role(Role::Employee)->create(['name' => 'Eli Elsewhere']);

        foreach ([$gulfColleague, $this->inOman, $unplacedPeer, $elsewhere] as $person) {
            LeaveRequest::factory()->approved()->create(['user_id' => $person->id, 'starts_on' => '2027-02-03', 'ends_on' => '2027-02-04', 'days' => 2]);
        }

        $away = fn (User $user): array => app(HrOverview::class)->for($user)['away']->pluck('user.name')->sort()->values()->all();

        $this->assertSame(['Gail Gulf'], $away($this->inGulf), 'Their own company only.');
        $this->assertSame(['Pia Peer'], $away($unplaced), 'With no company: the people of their department who have none.');
        $this->assertSame(['Gail Gulf'], $away($this->gulfHr), 'Country HR: their country.');
        $this->assertSame(['Eli Elsewhere', 'Gail Gulf', 'Omar Oman', 'Pia Peer'], $away($this->groupHr), 'Group HR: everyone, as before.');

        $viewer = User::factory()->role(Role::Manager)->create();
        HrAccessGrant::factory()->holder($viewer)->country('OM')->viewer()->create();
        $this->assertContains('Omar Oman', $away($viewer), 'A country manager sees their country.');
    }
}
