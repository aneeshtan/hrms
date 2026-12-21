<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\HrAccess;
use App\Hr\LeaveStatus;
use App\Hr\LeaveType;
use App\Models\HrApprovalDelegation;
use App\Models\HrApprovalStandIn;
use App\Models\HrAttendanceExplanation;
use App\Models\HrExpenseClaim;
use App\Models\HrTravelRequest;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Delegation: while a manager is away, the colleague they named decides what waits for them at the manager step
 * (leave, trips, expense claims, attendance explanations), and the record says it was on their behalf. A delegate
 * never decides their own request, inherits nothing further down a chain, and sees nothing beyond the items that wait
 * for them; the delegation counts only from its first to its last day.
 */
class ApprovalDelegationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $manager;

    private User $person;

    private User $delegate;

    private User $outsider;

    protected function setUp(): void
    {
        parent::setUp();

        // Monday 1 February 2027 in Dubai.
        $this->travelTo(CarbonImmutable::parse('2027-02-01 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->manager = User::factory()->role(Role::Employee)->create(['name' => 'Mona Manager']);
        $this->person = User::factory()->role(Role::Employee)->reportsTo($this->manager)->create(['name' => 'Sami Staff']);
        $this->delegate = User::factory()->role(Role::Employee)->reportsTo($this->manager)->create(['name' => 'Dina Delegate']);
        $this->outsider = User::factory()->role(Role::Employee)->create(['name' => 'Omar Outsider']);
    }

    private function delegateFromToday(string $until = '2027-02-05'): HrApprovalDelegation
    {
        return HrApprovalDelegation::factory()->from($this->manager)->to($this->delegate)->between('2027-02-01', $until)->create();
    }

    private function pendingLeave(User $person): LeaveRequest
    {
        return LeaveRequest::factory()->create(['user_id' => $person->id, 'type' => LeaveType::Annual, 'starts_on' => '2027-02-15', 'ends_on' => '2027-02-16', 'days' => 2]);
    }

    private function canDecide(User $actor, LeaveRequest $leave): bool
    {
        return app(HrAccess::class)->canDecide($actor, $leave->fresh());
    }

    public function test_the_manager_names_a_delegate_who_decides_leave_on_their_behalf(): void
    {
        $this->actingAsStaff($this->manager)->get(route('hr.index'))->assertOk()->assertSee('While you are away');
        $this->actingAsStaff($this->manager)->post(route('hr.delegations.store'), [
            'delegate_id' => $this->delegate->id, 'starts_on' => '2027-02-01', 'ends_on' => '2027-02-05', 'note' => 'Annual leave', 'from' => 'centre',
        ])->assertRedirect(route('hr.index').'#delegation')->assertSessionHas('hr_status', 'Dina Delegate decides for you from 1 Feb 2027 to 5 Feb 2027.');
        $this->assertSame(HrNotice::APPROVAL_DELEGATED, $this->delegate->unreadNotifications()->sole()->data['kind']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'hr_delegation_named']);

        $this->actingAsStaff($this->person)->post(route('hr.leave.store'), ['type' => 'annual', 'starts_on' => '2027-02-15', 'ends_on' => '2027-02-16'])->assertSessionHas('hr_status');
        $leave = LeaveRequest::query()->sole();
        $this->assertSame(1, $this->manager->unreadNotifications()->where('data->kind', HrNotice::LEAVE_REQUESTED)->count());
        $this->assertSame(1, $this->delegate->unreadNotifications()->where('data->kind', HrNotice::LEAVE_REQUESTED)->count());

        $this->actingAsStaff($this->delegate)->get(route('hr.index'))->assertOk()
            ->assertSee('Waiting for your decision (1)')->assertSee('Deciding for others')->assertSee('For Mona Manager');

        $this->actingAsStaff($this->delegate)->put(route('hr.leave.decide', $leave), ['decision' => 'approve'])->assertSessionHas('hr_status');
        $leave->refresh();
        $this->assertSame(LeaveStatus::Approved, $leave->status);
        $this->assertSame($this->delegate->id, $leave->decided_by);
        $standIn = HrApprovalStandIn::query()->sole();
        $this->assertSame([$this->delegate->id, $this->manager->id, HrApprovalStandIn::DELEGATION], [$standIn->actor_id, $standIn->on_behalf_of_id, $standIn->via]);
        $this->assertStringContainsString('approved by Dina Delegate on behalf of Mona Manager.', $this->person->unreadNotifications()->where('data->kind', HrNotice::LEAVE_DECIDED)->sole()->data['body']);
        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertSee('Decided by Dina Delegate on behalf of Mona Manager');
    }

    public function test_the_delegation_counts_only_from_its_first_to_its_last_day(): void
    {
        HrApprovalDelegation::factory()->from($this->manager)->to($this->delegate)->between('2027-02-02', '2027-02-03')->create();
        $leave = $this->pendingLeave($this->person);

        $this->assertFalse($this->canDecide($this->delegate, $leave), 'Not before its first day.');
        $this->actingAsStaff($this->delegate)->put(route('hr.leave.decide', $leave), ['decision' => 'approve'])->assertSessionHas('hr_error');

        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));
        $this->assertTrue($this->canDecide($this->delegate, $leave), 'On its first day.');
        $this->travelTo(CarbonImmutable::parse('2027-02-03 19:00:00', 'UTC'));
        $this->assertTrue($this->canDecide($this->delegate, $leave), 'On its last day, late in the evening in Dubai.');
        $this->travelTo(CarbonImmutable::parse('2027-02-04 06:00:00', 'UTC'));
        $this->assertFalse($this->canDecide($this->delegate, $leave), 'Not after its last day.');
        $this->actingAsStaff($this->delegate)->get(route('hr.index'))->assertDontSee('Waiting for your decision');
    }

    public function test_a_delegate_never_decides_their_own_request(): void
    {
        $this->delegateFromToday();
        $own = $this->pendingLeave($this->delegate);

        $this->assertFalse($this->canDecide($this->delegate, $own));
        $this->actingAsStaff($this->delegate)->put(route('hr.leave.decide', $own), ['decision' => 'approve'])->assertSessionHas('hr_error');
        $this->assertSame(LeaveStatus::Pending, $own->fresh()->status);
        $this->actingAsStaff($this->delegate)->get(route('hr.index'))->assertDontSee('Waiting for your decision');

        $trip = HrTravelRequest::factory()->create(['user_id' => $this->delegate->id, 'status' => HrTravelRequest::WAITING_MANAGER, 'submitted_at' => now()]);
        $this->actingAsStaff($this->delegate)->post(route('hr.travel.trips.approve', $trip))->assertForbidden();
    }

    public function test_there_are_no_chains_a_delegates_delegate_inherits_nothing(): void
    {
        $this->delegateFromToday();
        $third = User::factory()->role(Role::Employee)->create(['name' => 'Tariq Third']);
        $delegatesReport = User::factory()->role(Role::Employee)->reportsTo($this->delegate)->create(['name' => 'Rana Report']);
        HrApprovalDelegation::factory()->from($this->delegate)->to($third)->between('2027-02-01', '2027-02-05')->create();

        $managersTeam = $this->pendingLeave($this->person);
        $delegatesTeam = $this->pendingLeave($delegatesReport);

        $this->assertTrue($this->canDecide($this->delegate, $managersTeam));
        $this->assertFalse($this->canDecide($third, $managersTeam), 'The delegate passes on only their own team, not what was delegated to them.');
        $this->assertTrue($this->canDecide($third, $delegatesTeam));
        $this->actingAsStaff($third)->get(route('hr.index'))->assertSee('Rana Report')->assertDontSee('Sami Staff');
    }

    public function test_a_delegate_sees_only_the_items_waiting_for_them(): void
    {
        $this->delegateFromToday();
        $claim = HrExpenseClaim::factory()->create(['user_id' => $this->person->id, 'status' => HrExpenseClaim::WAITING_MANAGER, 'submitted_at' => now()]);
        $notTheirs = HrExpenseClaim::factory()->create(['user_id' => $this->outsider->id, 'status' => HrExpenseClaim::WAITING_MANAGER, 'submitted_at' => now()]);

        $this->actingAsStaff($this->delegate)->get(route('hr.travel.claims.show', $claim))->assertOk();
        $this->actingAsStaff($this->delegate)->get(route('hr.travel.claims.show', $notTheirs))->assertForbidden();
        $this->actingAsStaff($this->delegate)->get(route('hr.people.file', $this->person))->assertForbidden();

        $this->actingAsStaff($this->delegate)->post(route('hr.travel.claims.approve', $claim))->assertSessionHas('hr_status', 'Approved. HR approves it for payment next.');
        $claim->refresh();
        $this->assertSame(HrExpenseClaim::WAITING_HR, $claim->status);
        $this->assertSame($this->delegate->id, $claim->manager_approved_by);
        $this->assertSame(HrApprovalStandIn::DELEGATION, HrApprovalStandIn::query()->where('subject_type', 'claim')->sole()->via);

        // Once it no longer waits for them, the claim is closed to them again, and payment stays with HR.
        $this->actingAsStaff($this->delegate)->get(route('hr.travel.claims.show', $claim))->assertForbidden();
        $this->actingAsStaff($this->delegate)->put(route('hr.travel.claims.settle', $claim), ['method' => HrExpenseClaim::PAID_DIRECTLY, 'paid_on' => '2027-02-10'])->assertForbidden();
    }

    public function test_a_delegate_approves_trips_and_attendance_explanations_on_the_managers_behalf(): void
    {
        $this->delegateFromToday();
        $trip = HrTravelRequest::factory()->create(['user_id' => $this->person->id, 'status' => HrTravelRequest::WAITING_MANAGER, 'submitted_at' => now()]);
        $explanation = HrAttendanceExplanation::factory()->create(['user_id' => $this->person->id]);

        $this->actingAsStaff($this->delegate)->get(route('hr.travel.index'))->assertOk()->assertSee('Abu Dhabi');
        $this->actingAsStaff($this->delegate)->post(route('hr.travel.trips.approve', $trip))->assertSessionHas('hr_status');
        $this->assertSame(HrTravelRequest::APPROVED, $trip->fresh()->status);
        $this->assertSame($this->delegate->id, $trip->fresh()->manager_approved_by);

        $this->actingAsStaff($this->delegate)->get(route('hr.index'))->assertSee('Attendance explanations (1)');
        $this->actingAsStaff($this->delegate)->put(route('hr.attendance.explanations.decide', $explanation), ['decision' => 'accept'])->assertSessionHas('hr_status');
        $this->assertSame(HrAttendanceExplanation::ACCEPTED, $explanation->fresh()->status);
        $this->assertStringContainsString('accepted by Dina Delegate on behalf of Mona Manager', $this->person->unreadNotifications()->where('data->kind', HrNotice::ATTENDANCE_EXPLAIN_DECIDED)->sole()->data['body']);
        $this->assertSame(['trip', 'explanation'], HrApprovalStandIn::query()->orderBy('id')->pluck('subject_type')->all());

        // The outsider stands in for nobody.
        $other = HrAttendanceExplanation::factory()->create(['user_id' => $this->person->id, 'work_date' => '2027-01-28']);
        $this->actingAsStaff($this->outsider)->put(route('hr.attendance.explanations.decide', $other), ['decision' => 'accept'])->assertForbidden();
    }

    public function test_the_delegate_must_be_an_active_colleague_and_dates_may_not_overlap(): void
    {
        $gone = User::factory()->role(Role::Employee)->create(['name' => 'Gone Person', 'is_active' => false]);
        $store = fn (array $input) => $this->actingAsStaff($this->manager)->post(route('hr.delegations.store'), ['starts_on' => '2027-02-01', 'ends_on' => '2027-02-05', ...$input]);

        $store(['delegate_id' => $gone->id])->assertSessionHas('hr_error', 'The delegate must be an active member of staff.');
        $store(['delegate_id' => $this->manager->id])->assertSessionHas('hr_error', 'Choose someone other than yourself.');
        $store(['delegate_id' => $this->delegate->id, 'starts_on' => '2027-02-05', 'ends_on' => '2027-02-01'])->assertSessionHas('hr_error');
        $store(['delegate_id' => $this->delegate->id])->assertSessionHas('hr_status');
        $store(['delegate_id' => $this->outsider->id, 'starts_on' => '2027-02-05', 'ends_on' => '2027-02-09'])->assertSessionHas('hr_error');
        $this->assertSame(1, HrApprovalDelegation::query()->count());
    }

    public function test_the_manager_or_their_hr_ends_a_delegation_and_nobody_else_does(): void
    {
        $delegation = $this->delegateFromToday();
        $leave = $this->pendingLeave($this->person);

        $this->actingAsStaff($this->outsider)->delete(route('hr.delegations.end', $delegation))->assertForbidden();
        $this->actingAsStaff($this->delegate)->delete(route('hr.delegations.end', $delegation))->assertForbidden();
        $this->assertTrue($this->canDecide($this->delegate, $leave));

        $this->actingAsStaff($this->hr)->delete(route('hr.delegations.end', $delegation), ['from' => 'approvals'])->assertSessionHas('hr_status');
        $this->assertNotNull($delegation->fresh()->ended_at);
        $this->assertFalse($this->canDecide($this->delegate, $leave));
        $this->assertDatabaseHas('audit_logs', ['action' => 'hr_delegation_ended']);
    }
}
