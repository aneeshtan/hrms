<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Hiring\Requisitions;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrApplication;
use App\Models\HrCandidate;
use App\Models\HrCompany;
use App\Models\HrRequisition;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/** Hiring for a group of companies: HR works on the requisitions and candidates of their own companies only. */
class HiringScopeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $oman;

    private User $groupHr;

    private User $gulfHr;

    private User $omanHr;

    private User $viewer;

    private HrRequisition $gulfJob;

    private HrRequisition $omanJob;

    private HrApplication $gulfApplication;

    private HrApplication $omanApplication;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);

        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        $this->gulfHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Aisha Gulf']);
        HrAccessGrant::factory()->holder($this->gulfHr)->country('AE')->create();
        $this->omanHr = User::factory()->role(Role::Employee)->create(['name' => 'Omar Oman']);
        HrAccessGrant::factory()->holder($this->omanHr)->company($this->oman)->create();
        $this->viewer = User::factory()->role(Role::Manager)->create(['name' => 'Vera Viewer']);
        HrAccessGrant::factory()->holder($this->viewer)->country('OM')->viewer()->create();

        $requester = User::factory()->role(Role::Employee)->create();
        EmployeeProfile::query()->create(['user_id' => $requester->id, 'company_id' => $this->gulf->id]);
        $this->gulfJob = HrRequisition::factory()->approved()->create(['title' => 'Gulf driver', 'company_id' => $this->gulf->id, 'requested_by' => $requester->id]);
        $this->omanJob = HrRequisition::factory()->approved()->create(['title' => 'Oman clerk', 'company_id' => $this->oman->id, 'requested_by' => $requester->id]);

        $this->gulfApplication = HrApplication::factory()->create([
            'requisition_id' => $this->gulfJob->id,
            'candidate_id' => HrCandidate::factory()->create(['name' => 'Gulf Candidate', 'email' => 'gulf.candidate@example.test'])->id,
        ]);
        $this->omanApplication = HrApplication::factory()->create([
            'requisition_id' => $this->omanJob->id,
            'candidate_id' => HrCandidate::factory()->create(['name' => 'Oman Candidate', 'email' => 'oman.candidate@example.test'])->id,
        ]);
    }

    public function test_group_hr_sees_every_requisition_and_candidate_as_before(): void
    {
        $this->actingAsStaff($this->groupHr)->get(route('hr.hiring.index'))->assertOk()
            ->assertSee('Gulf driver')->assertSee('Oman clerk')
            ->assertSee('Gulf Candidate')->assertSee('Oman Candidate')
            ->assertSee('Offer letters and referral rules');
        $this->actingAsStaff($this->groupHr)->get(route('hr.hiring.applications.show', $this->omanApplication))->assertOk();
    }

    public function test_country_hr_cannot_see_or_act_on_another_countrys_candidates(): void
    {
        $this->actingAsStaff($this->gulfHr)->get(route('hr.hiring.index'))->assertOk()
            ->assertSee('Gulf driver')->assertDontSee('Oman clerk')
            ->assertSee('Gulf Candidate')->assertDontSee('Oman Candidate')
            ->assertDontSee('Offer letters and referral rules');

        $this->actingAsStaff($this->gulfHr)->get(route('hr.hiring.applications.show', $this->gulfApplication))->assertOk();
        $this->actingAsStaff($this->gulfHr)->get(route('hr.hiring.applications.show', $this->omanApplication))->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->get(route('hr.hiring.requisitions.show', $this->omanJob))->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.hiring.applications.stage', $this->omanApplication), ['stage' => 'screening'])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.hiring.applications.store', $this->omanJob), ['candidate_id' => $this->gulfApplication->candidate_id])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.hiring.applications.store', $this->gulfJob), ['candidate_id' => $this->omanApplication->candidate_id])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.hiring.settings'), ['referral_rate' => 5, 'clawback_months' => 6])->assertForbidden();

        $this->assertSame('new', $this->omanApplication->fresh()->stage);
        $this->actingAsStaff($this->omanHr)->put(route('hr.hiring.applications.stage', $this->omanApplication), ['stage' => 'screening'])->assertSessionHas('hr_status');
        $this->assertSame('screening', $this->omanApplication->fresh()->stage);
    }

    public function test_scoped_hr_raises_a_requisition_only_for_a_company_they_look_after(): void
    {
        $base = ['title' => 'Accountant', 'reason' => 'new', 'headcount' => 1, 'employment_type' => 'employee'];

        $this->actingAsStaff($this->gulfHr)->post(route('hr.hiring.requisitions.store'), $base)->assertSessionHas('hr_error', 'Choose the company the requisition is for.');
        $this->actingAsStaff($this->gulfHr)->post(route('hr.hiring.requisitions.store'), [...$base, 'company_id' => $this->oman->id])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->gulfHr)->post(route('hr.hiring.requisitions.store'), [...$base, 'company_id' => $this->gulf->id])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->groupHr)->post(route('hr.hiring.requisitions.store'), $base)->assertSessionHas('hr_status');

        $this->assertSame(2, HrRequisition::query()->where('title', 'Accountant')->count());
    }

    public function test_a_waiting_requisition_goes_to_the_hr_of_its_company(): void
    {
        $requester = User::factory()->role(Role::Employee)->create();
        $waiting = HrRequisition::factory()->create(['company_id' => $this->oman->id, 'requested_by' => $requester->id, 'status' => HrRequisition::WAITING, 'approval_step' => HrRequisition::STEP_HR]);

        $this->assertSame(['Gina Group', 'Omar Oman'], app(Requisitions::class)->approvers($waiting)->pluck('name')->sort()->values()->all());
        $this->assertFalse(app(Requisitions::class)->canDecide($this->gulfHr, $waiting));
        $this->assertTrue(app(Requisitions::class)->canDecide($this->omanHr, $waiting));
        $this->actingAsStaff($this->gulfHr)->put(route('hr.hiring.requisitions.decide', $waiting), ['action' => 'approve'])->assertForbidden();
    }

    public function test_a_talent_pool_candidate_is_seen_by_group_hr_and_whoever_added_them(): void
    {
        $this->actingAsStaff($this->gulfHr)->post(route('hr.hiring.candidates.store'), ['name' => 'Pool Person', 'email' => 'pool@example.test', 'source' => 'direct'])->assertSessionHas('hr_status');

        $this->actingAsStaff($this->gulfHr)->get(route('hr.hiring.index'))->assertSee('Pool Person');
        $this->actingAsStaff($this->groupHr)->get(route('hr.hiring.index'))->assertSee('Pool Person');
        $this->actingAsStaff($this->omanHr)->get(route('hr.hiring.index'))->assertDontSee('Pool Person');
    }

    public function test_a_viewer_reads_requisitions_of_their_companies_without_candidates(): void
    {
        $this->actingAsStaff($this->viewer)->get(route('hr.hiring.index'))->assertOk()
            ->assertSee('Oman clerk')->assertDontSee('Gulf driver')->assertDontSee('Oman Candidate');
        $this->actingAsStaff($this->viewer)->get(route('hr.hiring.requisitions.show', $this->omanJob))->assertOk()
            ->assertSee('Oman clerk')->assertDontSee('Oman Candidate')->assertDontSee('oman.candidate@example.test');
        $this->actingAsStaff($this->viewer)->get(route('hr.hiring.requisitions.show', $this->gulfJob))->assertForbidden();
        $this->actingAsStaff($this->viewer)->get(route('hr.hiring.applications.show', $this->omanApplication))->assertForbidden();
    }

    public function test_the_candidate_list_pages_and_searches_in_the_database(): void
    {
        HrCandidate::factory()->count(60)->create();

        $this->actingAsStaff($this->groupHr)->get(route('hr.hiring.index'))->assertOk()->assertSee('Page 1 of 2');
        $this->actingAsStaff($this->groupHr)->get(route('hr.hiring.index', ['q' => 'oman.candidate']))->assertOk()
            ->assertSee('Oman Candidate')->assertDontSee('Gulf Candidate');
    }
}
