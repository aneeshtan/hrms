<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\HrOverview;
use App\Hr\LeaveStatus;
use App\Models\AuditLog;
use App\Models\HrLeaveType;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Leave HR asks for when someone cannot ask themselves: their manager decides it, never the one who asked. */
class LeaveOnBehalfTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $admin;

    private User $hr;

    private User $secondHr;

    private User $manager;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));

        $this->admin = User::factory()->role(Role::Administrator)->create(['name' => 'Ada Admin']);
        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->secondHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Huda HR']);
        $this->manager = User::factory()->role(Role::Manager)->create(['name' => 'Mona Manager']);
        $this->person = User::factory()->role(Role::Employee)->reportsTo($this->manager)->create(['name' => 'Sami Staff']);
    }

    /** @param  array<string, mixed>  $changes */
    private function ask(User $actor, User $for, array $changes = []): TestResponse
    {
        return $this->actingAsStaff($actor)->post(route('hr.leave.behalf'), ['behalf' => [
            'user_id' => $for->id, 'type' => 'sick', 'starts_on' => '2027-02-02', 'ends_on' => '2027-02-04', 'reason' => 'In hospital', ...$changes,
        ]]);
    }

    private function decide(User $actor, LeaveRequest $leave, string $decision = 'approve'): TestResponse
    {
        return $this->actingAsStaff($actor)->put(route('hr.leave.decide', $leave), ['decision' => $decision, 'note' => 'Get well']);
    }

    public function test_hr_asks_for_someone_and_only_their_manager_decides(): void
    {
        $this->ask($this->hr, $this->person)->assertRedirect(route('hr.index').'#on-behalf')
            ->assertSessionHas('hr_status', 'Leave of 3 days for Sami Staff is sent to Mona Manager for approval.');

        $leave = LeaveRequest::query()->sole();
        $this->assertSame([$this->person->id, $this->hr->id, LeaveStatus::Pending], [$leave->user_id, $leave->requested_by, $leave->status]);
        $this->assertSame($this->hr->id, AuditLog::query()->where('action', 'leave_requested')->sole()->user_id);

        $bell = $this->manager->unreadNotifications()->sole();
        $this->assertSame('Leave request for Sami Staff', $bell->data['title']);
        $this->assertStringContainsString('asked for by Hana HR in HR on their behalf', $bell->data['body']);
        $this->assertSame(HrNotice::LEAVE_ON_BEHALF, $this->person->unreadNotifications()->sole()->data['kind']);

        // Nobody else in HR, nor an administrator, takes the manager's decision.
        foreach ([$this->hr, $this->secondHr, $this->admin, $this->person] as $other) {
            $this->decide($other, $leave)->assertSessionHas('hr_error');
            $this->assertSame(0, app(HrOverview::class)->for($other)['toDecide']->count());
        }
        $this->assertSame(LeaveStatus::Pending, $leave->fresh()->status);

        $this->actingAsStaff($this->hr)->get(route('hr.index'))->assertOk()
            ->assertSee('Leave for someone who cannot ask')->assertSee('Sent by HR')->assertSee('With Mona Manager')->assertSee('name="behalf[user_id]"', false);
        $this->actingAsStaff($this->manager)->get(route('hr.index'))->assertOk()
            ->assertSee('Waiting for your decision (1)')->assertSee('Asked for by Hana HR in HR, on their behalf')->assertDontSee('Leave for someone who cannot ask');
        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()->assertSee('Asked for by Hana HR in HR');

        $this->decide($this->manager, $leave)->assertSessionHas('hr_status');
        $this->assertSame([LeaveStatus::Approved, $this->manager->id], [$leave->fresh()->status, $leave->fresh()->decided_by]);
        $this->assertSame('Leave for Sami Staff approved', $this->hr->unreadNotifications()->sole()->data['title']);
    }

    public function test_without_a_manager_someone_else_in_hr_decides_and_never_the_one_who_asked(): void
    {
        $this->ask($this->hr, $this->manager)->assertSessionHas('hr_status');
        $leave = LeaveRequest::query()->sole();

        $this->assertSame(1, $this->secondHr->unreadNotifications()->count());
        $this->assertSame(0, $this->hr->unreadNotifications()->count());
        $this->assertSame(0, app(HrOverview::class)->for($this->hr)['toDecide']->count());
        $this->assertSame(1, app(HrOverview::class)->for($this->secondHr)['toDecide']->count());
        $this->decide($this->hr, $leave)->assertSessionHas('hr_error');
        $this->decide($this->secondHr, $leave)->assertSessionHas('hr_status');
        $this->assertSame(LeaveStatus::Approved, $leave->fresh()->status);

        // A manager who has left does not hold it up either.
        $this->manager->forceFill(['is_active' => false])->save();
        $this->ask($this->hr, $this->person)->assertSessionHas('hr_status');
        $this->assertSame(1, app(HrOverview::class)->for($this->secondHr)['toDecide']->count());
        $this->decide($this->secondHr, LeaveRequest::query()->latest('id')->first())->assertSessionHas('hr_status');
    }

    public function test_hr_who_is_the_reporting_manager_decides_it_themselves(): void
    {
        $report = User::factory()->role(Role::Employee)->reportsTo($this->hr)->create();
        $this->ask($this->hr, $report)->assertSessionHas('hr_status');

        $this->assertSame(1, app(HrOverview::class)->for($this->hr)['toDecide']->count());
        $this->decide($this->hr, LeaveRequest::query()->sole())->assertSessionHas('hr_status');
    }

    public function test_the_document_can_be_missing_but_the_other_rules_hold(): void
    {
        HrLeaveType::factory()->create(['key' => 'surgery', 'label' => 'Surgery leave', 'needs_attachment' => true, 'attachment_over_days' => 0]);

        $this->actingAsStaff($this->person)->post(route('hr.leave.store'), ['type' => 'surgery', 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-01'])->assertSessionHas('hr_error');
        $this->ask($this->hr, $this->person, ['type' => 'surgery'])->assertSessionHas('hr_status');
        $this->ask($this->hr, $this->person)->assertSessionHas('hr_error', 'Sami Staff already has leave on those dates (2 Feb – 4 Feb 2027). Cancel it first or choose other dates.');

        $this->ask($this->hr, $this->person, ['reason' => ''])->assertSessionHasErrors('behalf.reason');
        $this->ask($this->hr, $this->hr)->assertSessionHasErrors('behalf.user_id');
        $this->ask($this->manager, $this->person)->assertForbidden();
        $this->assertSame(1, LeaveRequest::query()->count());

        $this->actingAsStaff($this->hr)->delete(route('hr.leave.cancel', LeaveRequest::query()->sole()), ['from' => 'on-behalf'])->assertRedirect(route('hr.index').'#on-behalf');
        $this->assertSame(LeaveStatus::Cancelled, LeaveRequest::query()->sole()->status);
    }
}
