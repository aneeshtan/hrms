<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Approvals\ApprovalSettings;
use App\Hr\HrAccess;
use App\Hr\LeaveStatus;
use App\Hr\LeaveType;
use App\Models\Department;
use App\Models\EmployeeProfile;
use App\Models\HrApprovalDelegation;
use App\Models\HrApprovalEscalation;
use App\Models\HrApprovalStandIn;
use App\Models\HrCompany;
use App\Models\HrExpenseClaim;
use App\Models\HrHoliday;
use App\Models\HrTravelRequest;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Reminders and escalations for requests waiting at a manager step: off until HR sets them, counted in the person's
 * working days without weekends and their country's confirmed holidays, sent once each, and after an escalation the
 * target may decide the request as well, on the manager's behalf.
 */
class ApprovalEscalationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $groupHr;

    private User $boss;

    private User $manager;

    private User $person;

    private User $head;

    private HrCompany $gulf;

    protected function setUp(): void
    {
        parent::setUp();

        // Thursday 4 February 2027 in Dubai.
        $this->travelTo(CarbonImmutable::parse('2027-02-04 06:00:00', 'UTC'));

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        $this->head = User::factory()->role(Role::Employee)->create(['name' => 'Huda Head']);
        $department = Department::factory()->headedBy($this->head)->create(['name' => 'Sales']);
        $this->boss = User::factory()->role(Role::Employee)->create(['name' => 'Bilal Boss']);
        $this->manager = User::factory()->role(Role::Employee)->reportsTo($this->boss)->inDepartment($department)->create(['name' => 'Mona Manager']);
        $this->person = User::factory()->role(Role::Employee)->reportsTo($this->manager)->inDepartment($department)->create(['name' => 'Sami Staff']);
        EmployeeProfile::query()->create(['user_id' => $this->person->id, 'company_id' => $this->gulf->id]);

        // Monday 8 February is a public holiday in the UAE.
        HrHoliday::factory()->create(['country' => 'AE', 'date' => '2027-02-08', 'name' => 'SAMPLE holiday']);
    }

    /** @param  array<string, mixed>  $escalation */
    private function setEscalation(array $escalation, ?int $companyId = null): void
    {
        app(ApprovalSettings::class)->save($companyId, ApprovalSettings::ESCALATION, $escalation, $this->groupHr);
    }

    private function runOn(string $date): void
    {
        $this->travelTo(CarbonImmutable::parse($date.' 05:00:00', 'UTC'));
        $this->artisan('hr:approval-reminders')->assertSuccessful();
    }

    private function leaveAskedToday(): LeaveRequest
    {
        return LeaveRequest::factory()->create(['user_id' => $this->person->id, 'type' => LeaveType::Annual, 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-02', 'days' => 2]);
    }

    /** @return list<string> */
    private function kinds(User $user): array
    {
        return $user->fresh()->unreadNotifications->pluck('data.kind')->all();
    }

    public function test_nothing_is_reminded_or_escalated_until_hr_sets_it(): void
    {
        $leave = $this->leaveAskedToday();

        $this->runOn('2027-03-01');

        $this->assertSame(0, HrApprovalEscalation::query()->count());
        $this->assertSame([], $this->kinds($this->manager));
        $this->assertFalse(app(HrAccess::class)->canDecide($this->boss, $leave->fresh()));
    }

    public function test_working_days_skip_weekends_and_holidays_then_remind_once_and_escalate_once(): void
    {
        $this->actingAsStaff($this->groupHr)->put(route('hr.leave-rules.approvals.save', 'escalation'), ['remind_after' => 2, 'escalate_after' => 3, 'target' => ApprovalSettings::MANAGERS_MANAGER])
            ->assertSessionHas('hr_status');
        $delegate = User::factory()->role(Role::Employee)->create(['name' => 'Dina Delegate']);
        HrApprovalDelegation::factory()->from($this->manager)->to($delegate)->between('2027-02-01', '2027-02-28')->create();
        $leave = $this->leaveAskedToday();

        // Friday is one working day; Saturday, Sunday and the Monday holiday add none.
        $this->runOn('2027-02-05');
        $this->runOn('2027-02-08');
        $this->assertSame(0, HrApprovalEscalation::query()->count());
        $this->assertNotContains(HrNotice::APPROVAL_REMINDER, $this->kinds($this->manager));

        // Tuesday is the second: the manager and their delegate are reminded, once.
        $this->runOn('2027-02-09');
        $this->runOn('2027-02-09');
        $this->assertSame([HrNotice::APPROVAL_REMINDER], array_values(array_filter($this->kinds($this->manager), fn (string $kind): bool => $kind === HrNotice::APPROVAL_REMINDER)));
        $this->assertContains(HrNotice::APPROVAL_REMINDER, $this->kinds($delegate));
        $this->assertFalse(app(HrAccess::class)->canDecide($this->boss, $leave->fresh()));

        // Wednesday is the third: escalated to the manager's manager, who may now decide it.
        $this->runOn('2027-02-10');
        $mark = HrApprovalEscalation::query()->sole();
        $this->assertSame([ApprovalSettings::MANAGERS_MANAGER, $this->boss->id], [$mark->target, $mark->target_id]);
        $this->assertContains(HrNotice::APPROVAL_ESCALATED, $this->kinds($this->boss));
        $this->assertContains(HrNotice::APPROVAL_ESCALATED, $this->kinds($this->manager));
        $this->runOn('2027-02-11');
        $this->assertSame(1, $this->boss->fresh()->unreadNotifications->where('data.kind', HrNotice::APPROVAL_ESCALATED)->count());

        $this->actingAsStaff($this->boss)->get(route('hr.index'))->assertOk()->assertSee('Sami Staff')->assertSee('Escalated to Bilal Boss on 10 Feb 2027');
        $this->actingAsStaff($this->boss)->put(route('hr.leave.decide', $leave), ['decision' => 'approve'])->assertSessionHas('hr_status');
        $this->assertSame(LeaveStatus::Approved, $leave->fresh()->status);
        $standIn = HrApprovalStandIn::query()->sole();
        $this->assertSame([$this->boss->id, $this->manager->id, HrApprovalStandIn::ESCALATION], [$standIn->actor_id, $standIn->on_behalf_of_id, $standIn->via]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'hr_approval_escalated']);
    }

    public function test_trips_and_claims_escalate_to_the_department_head_and_a_company_setting_overrides_the_group(): void
    {
        $this->setEscalation(['remind_after' => null, 'escalate_after' => 1, 'target' => ApprovalSettings::HR]);
        $this->setEscalation(['remind_after' => null, 'escalate_after' => 2, 'target' => ApprovalSettings::DEPARTMENT_HEAD], $this->gulf->id);
        $trip = HrTravelRequest::factory()->create(['user_id' => $this->person->id, 'status' => HrTravelRequest::WAITING_MANAGER, 'submitted_at' => now()]);
        $claim = HrExpenseClaim::factory()->create(['user_id' => $this->person->id, 'status' => HrExpenseClaim::WAITING_MANAGER, 'submitted_at' => now()]);

        $this->runOn('2027-02-05');
        $this->assertSame(0, HrApprovalEscalation::query()->whereNotNull('escalated_at')->count(), 'The company waits two working days, not the group\'s one.');

        $this->runOn('2027-02-09');
        $this->assertSame([$this->head->id, $this->head->id], HrApprovalEscalation::query()->orderBy('subject_type')->pluck('target_id')->all());

        $this->actingAsStaff($this->head)->get(route('hr.travel.claims.show', $claim))->assertOk();
        $this->actingAsStaff($this->head)->post(route('hr.travel.trips.approve', $trip))->assertSessionHas('hr_status');
        $this->assertSame($this->head->id, $trip->fresh()->manager_approved_by);
        $this->assertSame(HrApprovalStandIn::ESCALATION, HrApprovalStandIn::query()->where('subject_type', 'trip')->sole()->via);
    }

    public function test_an_item_waiting_for_hr_because_there_is_no_manager_is_not_escalated(): void
    {
        $this->setEscalation(['remind_after' => 1, 'escalate_after' => 2, 'target' => ApprovalSettings::MANAGERS_MANAGER]);
        $alone = User::factory()->role(Role::Employee)->create(['name' => 'Aziz Alone']);
        LeaveRequest::factory()->create(['user_id' => $alone->id, 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-01', 'days' => 1]);

        $this->runOn('2027-02-12');

        $this->assertSame(0, HrApprovalEscalation::query()->count());
    }

    public function test_the_escalation_falls_back_to_hr_when_the_chosen_target_does_not_exist(): void
    {
        $this->setEscalation(['remind_after' => null, 'escalate_after' => 1, 'target' => ApprovalSettings::MANAGERS_MANAGER]);
        $this->manager->forceFill(['reports_to_id' => null])->save();
        $leave = $this->leaveAskedToday();

        $this->runOn('2027-02-05');

        $mark = HrApprovalEscalation::query()->sole();
        $this->assertSame([ApprovalSettings::HR, null], [$mark->target, $mark->target_id]);
        $this->assertContains(HrNotice::APPROVAL_ESCALATED, $this->kinds($this->groupHr));
        $this->assertTrue(app(HrAccess::class)->canDecide($this->groupHr, $leave->fresh()));
    }

    public function test_the_settings_refuse_an_escalation_before_the_reminder(): void
    {
        $this->actingAsStaff($this->groupHr)->put(route('hr.leave-rules.approvals.save', 'escalation'), ['remind_after' => 3, 'escalate_after' => 2, 'target' => ApprovalSettings::HR])
            ->assertSessionHas('hr_error', 'Escalate later than the reminder: after more working days.');
        $this->assertNull(app(ApprovalSettings::class)->escalation($this->person));
    }
}
