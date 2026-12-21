<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Models\Department;
use App\Models\EmployeeMovement;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrApplication;
use App\Models\HrCandidate;
use App\Models\HrCompany;
use App\Models\HrGrade;
use App\Models\HrOffer;
use App\Models\HrPosition;
use App\Models\HrRequisition;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Positions as budgeted seats: HR keeps them per company, people fill them from their file, a requisition hires for
 * free seats and onboarding fills one, a movement moves a person between positions and a leaver frees theirs.
 */
class PositionsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $oman;

    private Department $sales;

    private User $groupHr;

    private User $secondHr;

    private User $gulfHr;

    private User $inGulf;

    private User $inOman;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));
        Storage::fake(config('hr.documents.disk'));

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);
        $this->sales = Department::factory()->create(['name' => 'Sales']);

        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        $this->secondHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Sam Second']);
        $this->gulfHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Aisha Gulf']);
        HrAccessGrant::factory()->holder($this->gulfHr)->country('AE')->create();

        $this->inGulf = $this->staffIn($this->gulf, 'Sami Gulf');
        $this->inOman = $this->staffIn($this->oman, 'Rami Oman');
    }

    private function staffIn(HrCompany $company, string $name): User
    {
        $user = User::factory()->role(Role::Employee)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'joined_on' => '2025-01-01']);

        return $user;
    }

    /** @return array<string, mixed> */
    private function input(array $changes = []): array
    {
        return ['title' => 'Account executive', 'company_id' => $this->gulf->id, 'department_id' => $this->sales->id, 'headcount' => 3, 'status' => 'open', ...$changes];
    }

    public function test_hr_adds_a_position_and_sees_budget_against_filled_by_company_and_department(): void
    {
        $this->actingAsStaff($this->gulfHr)->post(route('hr.organisation.positions.store'), $this->input())->assertRedirect();
        $position = HrPosition::query()->sole();
        $this->assertSame(3, $position->headcount);
        $this->assertDatabaseHas('audit_logs', ['action' => 'hr_position_added', 'entity_id' => (string) $position->id]);

        $this->actingAsStaff($this->gulfHr)->put(route('hr.people.position', $this->inGulf), ['position_id' => $position->id])->assertSessionHas('hr_status');
        $this->assertSame($position->id, $this->inGulf->employeeProfile()->value('position_id'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'employee_position_saved', 'entity_id' => (string) $this->inGulf->id]);

        $this->actingAsStaff($this->gulfHr)->get(route('hr.organisation.positions.index'))->assertOk()
            ->assertSeeInOrder(['Budget and people', 'SAMPLE Gulf', 'Sales', '1', '3', '1', '2'])
            ->assertSee('Account executive');
        $this->actingAsStaff($this->gulfHr)->get(route('hr.organisation.positions.index', ['position' => $position->id]))->assertOk()
            ->assertSee('Budgeted for 3, filled by 1, 2 vacancies.')->assertSee('Sami Gulf');

        // The person's file shows the position to everyone who reads it.
        $this->actingAsStaff($this->inGulf)->get(route('hr.people.file', $this->inGulf))->assertOk()->assertSee('Account executive')->assertDontSee('Fills position');
        $this->actingAsStaff($this->gulfHr)->get(route('hr.people.file', $this->inGulf))->assertOk()->assertSee('Fills position');
    }

    public function test_a_company_without_positions_sees_no_change(): void
    {
        $this->actingAsStaff($this->groupHr)->get(route('hr.people.file', $this->inGulf))->assertOk()->assertDontSee('id="position"', false);
        $this->actingAsStaff($this->groupHr)->get(route('hr.movements.index', ['member' => $this->inGulf->id]))->assertOk()->assertDontSee('mv-position');
        $this->actingAsStaff($this->groupHr)->get(route('hr.hiring.index'))->assertOk()->assertDontSee('req-position');
        $this->actingAsStaff($this->groupHr)->get(route('hr.organisation.positions.index'))->assertOk()->assertSee('No positions yet');
    }

    public function test_country_hr_keeps_only_the_positions_of_their_companies(): void
    {
        $omanPosition = HrPosition::factory()->in($this->oman)->create(['title' => 'SAMPLE Oman seat']);

        $this->actingAsStaff($this->gulfHr)->get(route('hr.organisation.positions.index'))->assertOk()->assertDontSee('SAMPLE Oman seat');
        $this->actingAsStaff($this->gulfHr)->get(route('hr.organisation.positions.index', ['position' => $omanPosition->id]))->assertOk()->assertDontSee('SAMPLE Oman seat');
        $this->actingAsStaff($this->gulfHr)->post(route('hr.organisation.positions.store'), $this->input(['company_id' => $this->oman->id]))->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.organisation.positions.update', $omanPosition), $this->input())->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.people.position', $this->inOman), ['position_id' => $omanPosition->id])->assertForbidden();

        $this->actingAsStaff($this->inGulf)->get(route('hr.organisation.positions.index'))->assertForbidden();
        $this->actingAsStaff($this->inGulf)->post(route('hr.organisation.positions.store'), $this->input())->assertForbidden();
        $this->assertSame(1, HrPosition::query()->count());
    }

    public function test_a_position_takes_only_its_own_company_while_open_and_with_a_free_seat(): void
    {
        $position = HrPosition::factory()->in($this->gulf)->create(['title' => 'Team lead', 'headcount' => 1]);
        $other = $this->staffIn($this->gulf, 'Other Gulf');

        $this->actingAsStaff($this->groupHr)->put(route('hr.people.position', $this->inOman), ['position_id' => $position->id])
            ->assertSessionHas('hr_error', 'The position "Team lead" belongs to another company or branch. Place Rami Oman there first, or choose a position of their own company.');
        $this->actingAsStaff($this->groupHr)->put(route('hr.people.position', $this->inGulf), ['position_id' => $position->id])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->groupHr)->put(route('hr.people.position', $other), ['position_id' => $position->id])
            ->assertSessionHas('hr_error', 'Every seat of "Team lead" is taken. Raise its budget, or move someone out of it first.');

        $position->update(['headcount' => 2, 'status' => HrPosition::FROZEN]);
        $this->actingAsStaff($this->groupHr)->put(route('hr.people.position', $other), ['position_id' => $position->id])
            ->assertSessionHas('hr_error', 'The position "Team lead" is frozen or out of its dates, so nobody new fills it.');

        // Its budget cannot drop below the people in it, and it cannot close with someone in it.
        $this->actingAsStaff($this->groupHr)->put(route('hr.organisation.positions.update', $position), $this->input(['title' => 'Team lead', 'headcount' => 1, 'status' => 'closed']))
            ->assertSessionHas('hr_error', '1 person fills "Team lead". Move them to another position before closing it.');
        $this->actingAsStaff($this->groupHr)->post(route('hr.organisation.positions.store'), $this->input(['headcount' => 0]))->assertSessionHasErrors('headcount');
        $this->actingAsStaff($this->groupHr)->post(route('hr.organisation.positions.store'), $this->input(['starts_on' => '2027-05-01', 'ends_on' => '2027-04-01']))
            ->assertSessionHas('hr_error', 'The position cannot end before it starts.');
    }

    public function test_a_position_cannot_report_to_itself_through_others(): void
    {
        $top = HrPosition::factory()->in($this->gulf)->create(['title' => 'Head']);
        $middle = HrPosition::factory()->in($this->gulf)->create(['title' => 'Lead', 'reports_to_position_id' => $top->id]);

        $this->actingAsStaff($this->groupHr)->put(route('hr.organisation.positions.update', $top), $this->input(['title' => 'Head', 'reports_to_position_id' => $middle->id]))
            ->assertSessionHas('hr_error', 'A position cannot report to itself, directly or through others.');
    }

    public function test_a_leaver_frees_their_seat_and_keeps_the_position_on_file(): void
    {
        $position = HrPosition::factory()->in($this->gulf)->create(['title' => 'Driver', 'headcount' => 1]);
        $this->inGulf->employeeProfile()->update(['position_id' => $position->id, 'left_on' => '2027-02-10']);

        $this->actingAsStaff($this->groupHr)->get(route('hr.organisation.positions.index', ['position' => $position->id]))->assertOk()
            ->assertSee('Budgeted for 1, filled by 1, 0 vacancies.')->assertSee('leaving on 10 Feb 2027');

        $this->travelTo(CarbonImmutable::parse('2027-02-11 06:00:00', 'UTC'));
        $this->actingAsStaff($this->groupHr)->get(route('hr.organisation.positions.index', ['position' => $position->id]))->assertOk()
            ->assertSee('Budgeted for 1, filled by 0, 1 vacancy.');
        $this->assertSame($position->id, $this->inGulf->employeeProfile()->value('position_id'));
    }

    public function test_a_movement_moves_a_person_to_another_position_once_a_second_person_approves(): void
    {
        $from = HrPosition::factory()->in($this->gulf)->create(['title' => 'Junior seller']);
        $to = HrPosition::factory()->in($this->gulf)->create(['title' => 'Senior seller']);
        $this->inGulf->employeeProfile()->update(['position_id' => $from->id]);

        $this->actingAsStaff($this->groupHr)->get(route('hr.movements.index', ['member' => $this->inGulf->id]))->assertOk()->assertSee('mv-position', false);
        $this->actingAsStaff($this->groupHr)->post(route('hr.movements.store'), [
            'member' => $this->inGulf->id, 'kind' => 'promotion', 'effective_on' => '2027-02-02', 'reason' => 'Annual review', 'position_id' => $to->id,
        ])->assertSessionHas('hr_status');
        $movement = EmployeeMovement::query()->sole();
        $this->assertSame(['from' => $from->id, 'to' => $to->id], $movement->changes['position_id']);

        $this->actingAsStaff($this->groupHr)->put(route('hr.movements.decide', $movement), ['action' => 'approve'])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->secondHr)->put(route('hr.movements.decide', $movement), ['action' => 'approve'])->assertSessionHas('hr_status');

        $this->assertSame($to->id, $this->inGulf->employeeProfile()->value('position_id'));
        $this->assertSame(EmployeeMovement::APPLIED, $movement->refresh()->status);
        $this->actingAsStaff($this->groupHr)->get(route('hr.people.file', $this->inGulf))->assertOk()->assertSee('Senior seller');
    }

    public function test_a_movement_names_only_an_open_position_of_a_company_the_hr_looks_after(): void
    {
        $omanSeat = HrPosition::factory()->in($this->oman)->create();
        $frozen = HrPosition::factory()->in($this->gulf)->frozen()->create(['title' => 'Frozen seat']);

        $this->actingAsStaff($this->gulfHr)->post(route('hr.movements.store'), [
            'member' => $this->inGulf->id, 'kind' => 'role_change', 'effective_on' => '2027-02-02', 'reason' => 'Change', 'position_id' => $omanSeat->id,
        ])->assertSessionHas('hr_error', 'Choose a position of a company you look after.');
        $this->actingAsStaff($this->gulfHr)->post(route('hr.movements.store'), [
            'member' => $this->inGulf->id, 'kind' => 'role_change', 'effective_on' => '2027-02-02', 'reason' => 'Change', 'position_id' => $frozen->id,
        ])->assertSessionHas('hr_error', 'The position "Frozen seat" is frozen, so nobody moves into it.');
        $this->assertSame(0, EmployeeMovement::query()->count());
    }

    public function test_a_requisition_hires_against_free_seats_and_onboarding_fills_one(): void
    {
        $grade = HrGrade::factory()->create(['code' => 'F']);
        $position = HrPosition::factory()->in($this->gulf)->create(['title' => 'Account executive', 'headcount' => 2, 'department_id' => $this->sales->id, 'grade_id' => $grade->id]);
        $this->inGulf->employeeProfile()->update(['position_id' => $position->id]);

        $this->actingAsStaff($this->groupHr)->get(route('hr.hiring.index'))->assertOk()->assertSee('Account executive · SAMPLE Gulf (1 free)');
        $raise = fn (User $by, int $headcount) => $this->actingAsStaff($by)->post(route('hr.hiring.requisitions.store'), [
            'title' => 'Account executive', 'reason' => 'new', 'headcount' => $headcount, 'employment_type' => 'employee', 'position_id' => $position->id,
        ]);

        $raise($this->groupHr, 2)->assertSessionHas('hr_error', 'The position "Account executive" has 1 seat free for hiring, after the requisitions already open on it.');
        $manager = User::factory()->role(Role::Manager)->create();
        User::factory()->role(Role::Employee)->reportsTo($manager)->create();
        $raise($manager, 1)->assertSessionHas('hr_error', 'Choose a position of a company you look after. Only HR raises a requisition against a position.');

        $raise($this->groupHr, 1)->assertRedirect();
        $requisition = HrRequisition::query()->sole();
        $this->assertSame([$this->gulf->id, $this->sales->id, $grade->id, $position->id], [$requisition->company_id, $requisition->department_id, $requisition->grade_id, $requisition->position_id]);

        // The open requisition holds the last free seat.
        $raise($this->groupHr, 1)->assertSessionHas('hr_error', 'The position "Account executive" has 0 seats free for hiring, after the requisitions already open on it.');

        $requisition->update(['status' => HrRequisition::APPROVED]);
        $candidate = HrCandidate::factory()->create(['name' => 'Nadia New', 'email' => 'nadia.new@example.test']);
        $application = HrApplication::factory()->create(['requisition_id' => $requisition->id, 'candidate_id' => $candidate->id, 'stage' => 'offer']);
        HrOffer::query()->create([
            'application_id' => $application->id, 'company_id' => $this->gulf->id, 'grade_id' => $grade->id, 'designation' => 'Account executive',
            'start_on' => '2027-03-01', 'probation_months' => 6, 'notice_months' => 1, 'currency' => 'USD', 'basic' => '3000.00', 'housing' => '0.00',
            'transport' => '0.00', 'other' => '0.00', 'range_check' => 'none', 'status' => HrOffer::ACCEPTED, 'prepared_by' => $this->groupHr->id,
            'letter_body' => 'Welcome.', 'sent_at' => now(), 'answered_at' => now(),
        ]);

        $this->actingAsStaff($this->groupHr)->post(route('hr.hiring.applications.onboard', $application), ['role' => Role::Employee->value])->assertSessionHas('hr_status');

        $hired = User::query()->where('email', 'nadia.new@example.test')->sole();
        $this->assertSame($position->id, $hired->employeeProfile()->value('position_id'));
        $this->actingAsStaff($this->groupHr)->get(route('hr.organisation.positions.index', ['position' => $position->id]))->assertOk()
            ->assertSee('Budgeted for 2, filled by 2, 0 vacancies.')->assertSee('Filled');
    }
}
