<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\LeaveDesk;
use App\Models\AuditLog;
use App\Models\EmployeeProfile;
use App\Models\LeaveAdjustment;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Monthly accrual, joiner proration, carry-forward and hand adjustments of annual leave. */
class LeaveAccrualTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 14 April 2027 in Dubai.
        $this->travelTo(CarbonImmutable::parse('2027-04-14 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff']);
    }

    /** @return array<string, float> */
    private function annual(User $user, int $year = 2027): array
    {
        return array_diff_key(app(LeaveDesk::class)->balance($user->fresh(), $year)['annual'], ['label' => 1, 'waiting' => 1]);
    }

    private function policy(array $changes = []): TestResponse
    {
        return $this->actingAsStaff($this->hr)->put(route('hr.allowances.update'), ['annual' => 24, 'sick' => 15, 'policy' => 1, 'accrual' => 1, 'carry_max' => 5, ...$changes]);
    }

    public function test_with_accrual_on_leave_is_earned_each_month_and_a_joiner_earns_from_the_joining_month(): void
    {
        LeaveRequest::factory()->approved()->create(['user_id' => $this->person->id, 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-03', 'days' => 3]);

        $this->assertSame(['allowance' => 25.0, 'adjusted' => 0.0, 'earned' => 25.0, 'taken' => 3.0, 'left' => 22.0, 'available' => 22.0], $this->annual($this->person));

        $this->policy()->assertSessionHas('hr_status');
        $this->assertSame(['accrual' => true, 'carry_max' => 5.0], app(LeaveDesk::class)->policy());

        // April is the fourth month: 4 of 24 twelfths, which is 8 days earned.
        $this->assertSame(['allowance' => 24.0, 'adjusted' => 0.0, 'earned' => 8.0, 'taken' => 3.0, 'left' => 21.0, 'available' => 5.0], $this->annual($this->person));

        // Joined in March: ten months of the year, two of them so far.
        $joiner = User::factory()->role(Role::Employee)->create();
        EmployeeProfile::factory()->create(['user_id' => $joiner->id, 'joined_on' => '2027-03-20']);
        $this->assertSame(['allowance' => 20.0, 'adjusted' => 0.0, 'earned' => 4.0, 'taken' => 0.0, 'left' => 20.0, 'available' => 4.0], $this->annual($joiner));
        $this->assertSame(24.0, $this->annual($joiner, 2028)['allowance']);
        $this->assertSame(0.0, $this->annual($joiner, 2028)['earned']);
        $this->assertSame(0.0, $this->annual($joiner, 2026)['allowance']);

        // Sick leave is never prorated.
        $this->assertSame(15.0, app(LeaveDesk::class)->balance($joiner, 2027)['sick']['available']);

        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()->assertSee('5 days earned and unused so far');

        // Saving only the two allowances (an older form) keeps the policy.
        $this->actingAsStaff($this->hr)->put(route('hr.allowances.update'), ['annual' => 24, 'sick' => 10]);
        $this->assertSame(['accrual' => true, 'carry_max' => 5.0], app(LeaveDesk::class)->policy());
    }

    public function test_hr_adjusts_a_balance_by_hand_and_others_cannot(): void
    {
        $adjust = fn (User $user, array $data) => $this->actingAsStaff($user)->post(route('hr.adjustments.store', $this->person), ['year' => 2027, ...$data]);

        $adjust($this->person, ['days' => 5, 'note' => 'Gift'])->assertForbidden();
        $adjust($this->hr, ['days' => 0, 'note' => 'Nothing'])->assertSessionHasErrors('days');
        $adjust($this->hr, ['days' => 2])->assertSessionHasErrors('note');
        $adjust($this->hr, ['days' => -4, 'note' => 'Taken before the system'])->assertSessionHas('hr_status');
        $adjust($this->hr, ['days' => 1.5, 'note' => 'Worked a public holiday'])->assertSessionHas('hr_status');

        $this->assertSame(['allowance' => 22.5, 'adjusted' => -2.5, 'earned' => 25.0, 'taken' => 0.0, 'left' => 22.5, 'available' => 22.5], $this->annual($this->person));
        $this->assertSame(25.0, $this->annual($this->person, 2028)['allowance']);
        $this->assertSame(2, AuditLog::query()->where('action', 'leave_adjusted')->count());

        $this->actingAsStaff($this->hr)->get(route('hr.index', ['person' => $this->person->id]))->assertOk()->assertSee('Taken before the system')->assertSee('22.5 days of 22.5');
        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertSee('Includes -2.5 days carried forward or adjusted');

        $first = LeaveAdjustment::query()->where('days', -4)->sole();
        $this->actingAsStaff($this->person)->delete(route('hr.adjustments.destroy', $first))->assertForbidden();
        $this->actingAsStaff($this->hr)->delete(route('hr.adjustments.destroy', $first))->assertSessionHas('hr_status');
        $this->assertSame(26.5, $this->annual($this->person)['left']);
    }

    public function test_unused_leave_is_carried_forward_once_up_to_the_limit(): void
    {
        $busy = User::factory()->role(Role::Employee)->create(['name' => 'Bashir Busy']);
        $spent = User::factory()->role(Role::Employee)->create(['name' => 'Salma Spent']);
        LeaveRequest::factory()->approved()->create(['user_id' => $busy->id, 'starts_on' => '2026-08-03', 'ends_on' => '2026-08-31', 'days' => 22.5]);
        LeaveRequest::factory()->approved()->create(['user_id' => $spent->id, 'starts_on' => '2026-08-03', 'ends_on' => '2026-09-04', 'days' => 25]);

        $this->actingAsStaff($this->person)->post(route('hr.leave.carry-forward'))->assertForbidden();
        $this->actingAsStaff($this->hr)->post(route('hr.leave.carry-forward'))->assertSessionHas('hr_error', 'Set the most days that can be carried forward first.');

        $this->policy(['accrual' => 0])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->hr)->post(route('hr.leave.carry-forward'))
            ->assertSessionHas('hr_status', 'Unused 2026 leave carried into 2027 for 3 people.');

        // 24 unused is capped at 5; 1.5 unused carries in full; nothing left carries nothing.
        $this->assertSame(5.0, $this->annual($this->person)['adjusted']);
        $this->assertSame(29.0, $this->annual($this->person)['left']);
        $this->assertSame(1.5, $this->annual($busy)['adjusted']);
        $this->assertSame(0.0, $this->annual($spent)['adjusted']);
        $this->assertSame('Carried forward from 2026', LeaveAdjustment::query()->where('user_id', $busy->id)->sole()->note);

        $this->actingAsStaff($this->hr)->post(route('hr.leave.carry-forward'))
            ->assertSessionHas('hr_status', 'Nothing to carry forward: nobody has unused 2026 leave that was not already carried.');
        $this->assertSame(3, LeaveAdjustment::query()->where('kind', LeaveAdjustment::KIND_CARRY)->count());
    }
}
