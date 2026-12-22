<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\LeaveStatus;
use App\Models\EmployeeTask;
use App\Models\HrApprovalDelegation;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/** Naming a colleague to cover during leave: they get the person's work notices and tasks, and decide for them. */
class LeaveCoverTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $manager;

    private User $cover;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();

        // Tuesday 2 February 2027 in Dubai.
        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));
        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->manager = User::factory()->role(Role::Manager)->create(['name' => 'Mona Manager']);
        $this->cover = User::factory()->role(Role::Manager)->create(['name' => 'Cora Cover']);
        $this->person = User::factory()->role(Role::Employee)->reportsTo($this->manager)->create(['name' => 'Sami Staff']);
    }

    public function test_the_colleague_covering_gets_the_work_notices_and_tasks_and_decides_during_the_leave(): void
    {
        $ask = fn (User $user, array $data) => $this->actingAsStaff($user)->post(route('hr.leave.store'), ['type' => 'annual', 'starts_on' => '2027-02-08', 'ends_on' => '2027-02-12', ...$data]);

        $this->actingAsStaff($this->manager)->get(route('hr.index'))->assertOk()->assertSee('Who covers for you (optional)');
        $ask($this->manager, ['replacement_id' => $this->manager->id])->assertSessionHas('hr_error', 'Choose a colleague to cover for you, not yourself.');

        $ask($this->manager, ['replacement_id' => $this->cover->id])->assertSessionHas('hr_status');
        $leave = LeaveRequest::query()->sole();
        $this->assertSame($this->cover->id, $leave->replacement_id);
        $this->assertSame('Mona Manager asked you to cover for them', $this->cover->notifications()->sole()->data['title']);
        $this->assertStringContainsString('covered by Cora Cover', $this->hr->notifications()->sole()->data['body']);

        $this->actingAsStaff($this->hr)->put(route('hr.leave.decide', $leave), ['decision' => 'approve'])->assertSessionHas('hr_status');
        $cover = HrApprovalDelegation::query()->sole();
        $this->assertSame([$this->manager->id, $this->cover->id, $leave->id, '2027-02-08', '2027-02-12'], [$cover->delegator_id, $cover->delegate_id, $cover->leave_request_id, $cover->starts_on->toDateString(), $cover->ends_on->toDateString()]);
        $this->assertContains('You cover for Mona Manager', $this->cover->notifications()->pluck('data')->pluck('title')->all());

        // Before the leave starts nothing is passed on.
        $this->actingAsStaff($this->person)->post(route('hr.leave.store'), ['type' => 'annual', 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-01'])->assertSessionHas('hr_status');
        $this->assertSame(2, $this->cover->notifications()->count());

        // During the leave: the request reaches Cora too, and Cora may decide it.
        $this->travelTo(CarbonImmutable::parse('2027-02-09 06:00:00', 'UTC'));
        $this->actingAsStaff($this->person)->post(route('hr.leave.store'), ['type' => 'annual', 'starts_on' => '2027-03-08', 'ends_on' => '2027-03-08'])->assertSessionHas('hr_status');
        $copy = $this->cover->notifications()->get()->firstWhere('data.kind', HrNotice::LEAVE_REQUESTED);
        $this->assertNotNull($copy);
        $this->assertSame('Leave request from Sami Staff', $copy->data['title']);
        $this->assertSame(1, $this->cover->notifications()->get()->where('data.kind', HrNotice::LEAVE_REQUESTED)->count());

        $request = LeaveRequest::query()->where('user_id', $this->person->id)->whereDate('starts_on', '2027-03-08')->sole();
        $this->actingAsStaff($this->cover)->put(route('hr.leave.decide', $request), ['decision' => 'approve'])->assertSessionHas('hr_status');
        $this->assertSame(LeaveStatus::Approved, $request->fresh()->status);

        // Mona's open task waits for Cora too.
        $task = EmployeeTask::factory()->create(['user_id' => $this->person->id, 'assignee_id' => $this->manager->id, 'title' => 'Sign the induction form']);
        $this->actingAsStaff($this->cover)->get(route('hr.index'))->assertOk()->assertSee('Sign the induction form')->assertSee('Covering for Mona Manager');
        $this->actingAsStaff($this->cover)->put(route('hr.tasks.update', $task), ['action' => 'done'])->assertSessionHas('hr_status');
        $this->assertNotNull($task->fresh()->done_at);

        // Other work notices are passed on with whom they are for; personal ones are not.
        $this->manager->notify(new HrNotice(HrNotice::TASK_ASSIGNED, 'Onboarding of Sami Staff', 'A step is yours.', route('hr.index').'#tasks'));
        $this->assertContains('For Mona Manager (on leave): Onboarding of Sami Staff', $this->cover->notifications()->pluck('data')->pluck('title')->all());
        $this->manager->notify(new HrNotice(HrNotice::PAYSLIP_READY, 'Your payslip', 'February', route('hr.index')));
        $this->assertSame(0, $this->cover->notifications()->get()->where('data.kind', HrNotice::PAYSLIP_READY)->count());

        // After the leave the cover stops.
        $this->travelTo(CarbonImmutable::parse('2027-02-15 06:00:00', 'UTC'));
        $other = EmployeeTask::factory()->create(['user_id' => $this->person->id, 'assignee_id' => $this->manager->id, 'title' => 'Second step']);
        $this->actingAsStaff($this->cover)->put(route('hr.tasks.update', $other), ['action' => 'done'])->assertSessionHas('hr_error');
    }

    public function test_cancelling_approved_leave_ends_the_cover_and_a_declined_one_never_starts_it(): void
    {
        $this->actingAsStaff($this->person)->post(route('hr.leave.store'), ['type' => 'annual', 'starts_on' => '2027-02-08', 'ends_on' => '2027-02-09', 'replacement_id' => $this->cover->id]);
        $leave = LeaveRequest::query()->sole();
        $this->actingAsStaff($this->manager)->put(route('hr.leave.decide', $leave), ['decision' => 'approve']);
        $this->assertSame(1, HrApprovalDelegation::query()->whereNull('ended_at')->count());

        $this->actingAsStaff($this->person)->delete(route('hr.leave.cancel', $leave))->assertSessionHas('hr_status');
        $this->assertSame(0, HrApprovalDelegation::query()->whereNull('ended_at')->count());
        $this->assertContains('You no longer cover for Sami Staff', $this->cover->notifications()->pluck('data')->pluck('title')->all());

        $this->actingAsStaff($this->person)->post(route('hr.leave.store'), ['type' => 'annual', 'starts_on' => '2027-02-15', 'ends_on' => '2027-02-15', 'replacement_id' => $this->cover->id]);
        $second = LeaveRequest::query()->latest('id')->first();
        $this->actingAsStaff($this->manager)->put(route('hr.leave.decide', $second), ['decision' => 'decline', 'note' => 'Busy week']);
        $this->assertSame(1, HrApprovalDelegation::query()->count());
        $this->assertContains('No need to cover for Sami Staff', $this->cover->notifications()->pluck('data')->pluck('title')->all());
    }
}
