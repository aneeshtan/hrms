<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Approvals\ApprovalSettings;
use App\Hr\HrAccess;
use App\Hr\LeaveStatus;
use App\Hr\Travel\TravelRequests;
use App\Models\Department;
use App\Models\EmployeeProfile;
use App\Models\HrApprovalDelegation;
use App\Models\HrCompany;
use App\Models\HrLeaveApprovalStep;
use App\Models\HrTravelRequest;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Configurable approval steps: with nothing set every request is approved as it always was; a company's leave chain
 * runs step by step, leaves out steps that do not apply, never lets one person decide two steps, and honours the
 * delegate of a step's approver; a company's trip rule can make the department head approve every trip or those with
 * a large cash advance.
 */
class ApprovalStepsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $oman;

    private User $groupHr;

    private User $head;

    private User $manager;

    private User $person;

    private User $inOman;

    private Department $department;

    protected function setUp(): void
    {
        parent::setUp();

        // Monday 1 February 2027 in Dubai.
        $this->travelTo(CarbonImmutable::parse('2027-02-01 06:00:00', 'UTC'));

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);
        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        $this->head = User::factory()->role(Role::Employee)->create(['name' => 'Huda Head']);
        $this->department = Department::factory()->headedBy($this->head)->create(['name' => 'Sales']);
        $this->manager = User::factory()->role(Role::Employee)->inDepartment($this->department)->create(['name' => 'Mona Manager']);
        $this->person = $this->staff('Sami Staff', $this->gulf);
        $this->inOman = $this->staff('Omar Oman', $this->oman);
    }

    private function staff(string $name, HrCompany $company): User
    {
        $user = User::factory()->role(Role::Employee)->reportsTo($this->manager)->inDepartment($this->department)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id]);

        return $user;
    }

    /** @param  list<array<string, mixed>>  $steps */
    private function leaveSteps(array $steps, ?int $companyId = null): void
    {
        app(ApprovalSettings::class)->save($companyId ?? $this->gulf->id, ApprovalSettings::LEAVE, ['steps' => $steps], $this->groupHr);
    }

    private function ask(User $person, string $from, string $to): LeaveRequest
    {
        $this->actingAsStaff($person)->post(route('hr.leave.store'), ['type' => 'annual', 'starts_on' => $from, 'ends_on' => $to])->assertSessionHas('hr_status');

        return LeaveRequest::query()->where('user_id', $person->id)->latest('id')->firstOrFail();
    }

    private function decide(User $actor, LeaveRequest $leave, string $decision = 'approve'): TestResponse
    {
        return $this->actingAsStaff($actor)->put(route('hr.leave.decide', $leave), ['decision' => $decision, 'note' => 'Noted']);
    }

    public function test_with_nothing_set_leave_goes_to_the_line_manager_as_before(): void
    {
        // A single line-manager step is the standard rule, so it is not kept as a chain.
        $this->leaveSteps([['type' => ApprovalSettings::LINE_MANAGER]]);
        $this->assertNull(app(ApprovalSettings::class)->leaveSteps($this->person));

        $leave = $this->ask($this->person, '2027-02-15', '2027-02-19');

        $this->assertSame(0, HrLeaveApprovalStep::query()->count());
        $this->assertSame([HrNotice::LEAVE_REQUESTED], $this->manager->fresh()->unreadNotifications->pluck('data.kind')->all());
        $this->assertSame([], $this->head->fresh()->unreadNotifications->pluck('data.kind')->all());
        $this->assertTrue(app(HrAccess::class)->canDecide($this->groupHr, $leave));
        $this->assertFalse(app(HrAccess::class)->canDecide($this->head, $leave));
        $this->decide($this->manager, $leave)->assertSessionHas('hr_status', 'The leave is approved and Sami Staff is told.');
        $this->assertSame(LeaveStatus::Approved, $leave->fresh()->status);
    }

    public function test_longer_leave_also_needs_the_department_head_after_the_manager(): void
    {
        $this->leaveSteps([['type' => ApprovalSettings::LINE_MANAGER], ['type' => ApprovalSettings::DEPARTMENT_HEAD, 'over_days' => 3]]);

        $short = $this->ask($this->person, '2027-02-15', '2027-02-16');
        $this->assertSame([ApprovalSettings::LINE_MANAGER], HrLeaveApprovalStep::query()->where('leave_request_id', $short->id)->pluck('type')->all());
        $this->decide($this->manager, $short)->assertSessionHas('hr_status', 'The leave is approved and Sami Staff is told.');
        $this->assertSame(LeaveStatus::Approved, $short->fresh()->status);

        $long = $this->ask($this->person, '2027-03-01', '2027-03-05');
        $this->assertSame([ApprovalSettings::LINE_MANAGER, ApprovalSettings::DEPARTMENT_HEAD], HrLeaveApprovalStep::query()->where('leave_request_id', $long->id)->orderBy('position')->pluck('type')->all());
        $this->assertFalse(app(HrAccess::class)->canDecide($this->head, $long), 'The head waits for the manager.');

        $this->decide($this->manager, $long)->assertSessionHas('hr_status', 'Approved at your step. It goes to the next approver, and Sami Staff is told once it is decided.');
        $this->assertSame(LeaveStatus::Pending, $long->fresh()->status);
        $this->assertFalse(app(HrAccess::class)->canDecide($this->manager, $long->fresh()), 'Nobody decides two steps.');
        $this->assertSame(1, $this->head->fresh()->unreadNotifications->where('data.kind', HrNotice::LEAVE_REQUESTED)->count());
        $this->actingAsStaff($this->head)->get(route('hr.index'))->assertSee('Waiting for your decision (1)')->assertSee('Step 2 of 2: department head (Huda Head)');
        $this->actingAsStaff($this->manager)->get(route('hr.index'))->assertDontSee('Step 2 of 2');

        $this->decide($this->head, $long)->assertSessionHas('hr_status', 'The leave is approved and Sami Staff is told.');
        $this->assertSame(LeaveStatus::Approved, $long->fresh()->status);
        $this->assertSame($this->head->id, $long->fresh()->decided_by);
        $this->assertDatabaseHas('audit_logs', ['action' => 'leave_step_approved']);

        // Oman has nothing set: the standard rule.
        $omani = $this->ask($this->inOman, '2027-03-01', '2027-03-05');
        $this->assertSame(0, HrLeaveApprovalStep::query()->where('leave_request_id', $omani->id)->count());
    }

    public function test_a_step_is_left_out_when_nobody_can_take_it_or_its_approver_already_decides_an_earlier_one(): void
    {
        // The manager heads the department, and has no manager of their own.
        $this->department->update(['head_user_id' => $this->manager->id]);
        $this->leaveSteps([['type' => ApprovalSettings::LINE_MANAGER], ['type' => ApprovalSettings::MANAGERS_MANAGER], ['type' => ApprovalSettings::DEPARTMENT_HEAD], ['type' => ApprovalSettings::HR]]);

        $leave = $this->ask($this->person, '2027-02-15', '2027-02-16');

        $this->assertSame([ApprovalSettings::LINE_MANAGER, ApprovalSettings::HR], HrLeaveApprovalStep::query()->where('leave_request_id', $leave->id)->orderBy('position')->pluck('type')->all());
        $this->decide($this->manager, $leave);
        $this->assertFalse(app(HrAccess::class)->canDecide($this->head, $leave->fresh()));
        $this->decide($this->groupHr, $leave)->assertSessionHas('hr_status');
        $this->assertSame(LeaveStatus::Approved, $leave->fresh()->status);
    }

    public function test_hr_may_stand_in_at_one_step_but_not_two_and_a_decline_ends_the_chain(): void
    {
        $this->leaveSteps([['type' => ApprovalSettings::LINE_MANAGER], ['type' => ApprovalSettings::DEPARTMENT_HEAD]]);
        $leave = $this->ask($this->person, '2027-02-15', '2027-02-16');

        $this->decide($this->groupHr, $leave)->assertSessionHas('hr_status');
        $this->decide($this->groupHr, $leave)->assertSessionHas('hr_error');
        $this->assertSame(LeaveStatus::Pending, $leave->fresh()->status);

        $this->actingAsStaff($this->head)->put(route('hr.leave.decide', $leave), ['decision' => 'decline', 'note' => 'Busy month'])->assertSessionHas('hr_status');
        $this->assertSame(LeaveStatus::Declined, $leave->fresh()->status);
        $this->assertSame([HrLeaveApprovalStep::APPROVED, HrLeaveApprovalStep::DECLINED], HrLeaveApprovalStep::query()->where('leave_request_id', $leave->id)->orderBy('position')->pluck('status')->all());
    }

    public function test_a_named_persons_step_is_decided_by_them_or_their_delegate(): void
    {
        $director = User::factory()->role(Role::Employee)->create(['name' => 'Dalia Director']);
        $standIn = User::factory()->role(Role::Employee)->create(['name' => 'Sara Standin']);
        $this->leaveSteps([['type' => ApprovalSettings::PERSON, 'person_id' => $director->id]]);
        HrApprovalDelegation::factory()->from($director)->to($standIn)->between('2027-02-01', '2027-02-10')->create();

        $leave = $this->ask($this->person, '2027-02-15', '2027-02-16');

        $this->assertFalse(app(HrAccess::class)->canDecide($this->manager, $leave), 'The line manager is not a step here.');
        $this->assertSame(1, $standIn->fresh()->unreadNotifications->where('data.kind', HrNotice::LEAVE_REQUESTED)->count());
        $this->decide($standIn, $leave)->assertSessionHas('hr_status');
        $this->assertSame(LeaveStatus::Approved, $leave->fresh()->status);
        $this->assertStringContainsString('on behalf of Dalia Director', $this->person->fresh()->unreadNotifications->where('data.kind', HrNotice::LEAVE_DECIDED)->first()->data['body']);
    }

    public function test_a_company_can_make_the_head_approve_every_trip_or_those_with_a_large_advance(): void
    {
        $trips = app(TravelRequests::class);
        $domestic = fn (string $advance): HrTravelRequest => HrTravelRequest::factory()->create(['user_id' => $this->person->id, 'advance_requested' => $advance, 'advance_currency' => 'USD', 'status' => HrTravelRequest::WAITING_MANAGER, 'submitted_at' => now()])->load('user.employeeProfile');

        $this->assertFalse($trips->needsHead($domestic('600')), 'Standard: a trip at home needs no head.');

        app(ApprovalSettings::class)->save($this->gulf->id, ApprovalSettings::TRIPS, ['head' => ApprovalSettings::TRIP_HEAD_OVER, 'over_usd' => 500], $this->groupHr);
        $this->assertTrue(app(TravelRequests::class)->needsHead($domestic('600')));
        $this->assertFalse(app(TravelRequests::class)->needsHead($domestic('400')));

        app(ApprovalSettings::class)->save($this->gulf->id, ApprovalSettings::TRIPS, ['head' => ApprovalSettings::TRIP_HEAD_ALWAYS], $this->groupHr);
        $trip = $domestic('0');
        $this->actingAsStaff($this->manager)->post(route('hr.travel.trips.approve', $trip))->assertSessionHas('hr_status');
        $this->assertSame(HrTravelRequest::WAITING_HEAD, $trip->fresh()->status);
        $this->actingAsStaff($this->head)->post(route('hr.travel.trips.approve', $trip))->assertSessionHas('hr_status');
        $this->assertSame(HrTravelRequest::APPROVED, $trip->fresh()->status);
    }

    public function test_the_steps_are_checked_when_saved(): void
    {
        $save = fn (array $steps) => $this->actingAsStaff($this->groupHr)->put(route('hr.leave-rules.approvals.save', 'leave'), ['company_id' => $this->gulf->id, 'steps' => $steps]);

        $save([['type' => ApprovalSettings::PERSON]])->assertSessionHas('hr_error', 'A step for a named person needs an active member of staff.');
        $save([['type' => ApprovalSettings::DEPARTMENT_HEAD, 'over_days' => 3]])->assertSessionHas('hr_error', 'At least one step must apply to every request: leave its number of days empty.');
        $save([['type' => 'anyone']])->assertSessionHasErrors('steps.0.type');
        $save([['type' => ApprovalSettings::LINE_MANAGER], ['type' => ApprovalSettings::HR]])->assertSessionHas('hr_status');
        $this->assertSame([ApprovalSettings::LINE_MANAGER, ApprovalSettings::HR], array_column(app(ApprovalSettings::class)->leaveSteps($this->person), 'type'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'hr_approvals_saved']);

        $this->actingAsStaff($this->groupHr)->put(route('hr.leave-rules.approvals.save', 'leave'), ['company_id' => $this->gulf->id, 'inherit' => 1])->assertSessionHas('hr_status');
        $this->assertNull(app(ApprovalSettings::class)->leaveSteps($this->person));
        $this->actingAsStaff($this->groupHr)->get(route('hr.leave-rules.approvals', ['company' => $this->gulf->id]))->assertOk()->assertSee('Settings for SAMPLE Gulf')->assertSee('Standard: the line manager decides');
    }
}
