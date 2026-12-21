<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrSeparation;
use App\Models\HrSettlement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/** Exits follow the HR scope: HR works only on the leavers it looks after, and settlement amounts follow the pay rule. */
class ExitsScopeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $oman;

    private User $inGulf;

    private User $inOman;

    private User $groupHr;

    private User $gulfHrNoPay;

    private User $gulfHrPay;

    private User $omanHr;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-02-10 06:00:00', 'UTC'));

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);
        $this->inGulf = $this->staffIn($this->gulf, 'Gina Gulf');
        $this->inOman = $this->staffIn($this->oman, 'Omar Oman');

        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Group HR']);
        $this->gulfHrNoPay = $this->hrFor($this->gulf, false, 'Gulf HR without pay');
        $this->gulfHrPay = $this->hrFor($this->gulf, true, 'Gulf HR with pay');
        $this->omanHr = $this->hrFor($this->oman, true, 'Oman HR');
    }

    private function staffIn(HrCompany $company, string $name): User
    {
        $user = User::factory()->role(Role::Employee)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'joined_on' => '2024-01-01']);
        EmployeePay::factory()->create(['user_id' => $user->id, 'basic' => '3000.00', 'housing' => '1000.00']);

        return $user;
    }

    private function hrFor(HrCompany $company, bool $seesPay, string $name): User
    {
        $hr = User::factory()->role(Role::HumanResources)->create(['name' => $name]);
        $grant = HrAccessGrant::factory()->holder($hr)->company($company);
        ($seesPay ? $grant->seesPay() : $grant)->create();

        return $hr;
    }

    public function test_a_resignation_is_announced_to_hr_who_looks_after_the_person_only(): void
    {
        $this->actingAsStaff($this->inGulf)->post(route('hr.exits.store'), [
            'reason_category' => 'relocation', 'note' => 'Moving.', 'requested_last_day' => '2027-03-31',
        ])->assertRedirect();

        $this->assertSame(1, $this->gulfHrNoPay->notifications()->count());
        $this->assertSame(1, $this->gulfHrPay->notifications()->count());
        $this->assertSame(1, $this->groupHr->notifications()->count());
        $this->assertSame(0, $this->omanHr->notifications()->count());
    }

    public function test_hr_sees_and_works_only_on_the_exits_it_looks_after(): void
    {
        $gulfExit = HrSeparation::factory()->create(['user_id' => $this->inGulf->id]);
        $omanExit = HrSeparation::factory()->create(['user_id' => $this->inOman->id]);

        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.exits.index'))->assertOk()
            ->assertSee('Gina Gulf')->assertDontSee('Omar Oman')->assertSee('Exits in progress (1)');
        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.exits.show', $gulfExit))->assertOk();
        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.exits.show', $omanExit))->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->post(route('hr.exits.acknowledge', $omanExit))->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->put(route('hr.exits.accept', $omanExit), ['last_working_day' => '2027-03-02'])->assertForbidden();
        $this->assertSame(HrSeparation::SUBMITTED, $omanExit->fresh()->status);

        $this->actingAsStaff($this->groupHr)->get(route('hr.exits.index'))->assertOk()->assertSee('Gina Gulf')->assertSee('Omar Oman');
    }

    public function test_hr_without_pay_sees_no_settlement_amounts_and_cannot_calculate_one(): void
    {
        $separation = HrSeparation::factory()->accepted('2027-03-02')->create(['user_id' => $this->inGulf->id, 'decided_by' => $this->groupHr->id]);
        $this->inGulf->employeeProfile()->update(['left_on' => '2027-03-02']);

        $this->actingAsStaff($this->gulfHrNoPay)->post(route('hr.exits.settlement.calculate', $separation))->assertForbidden();
        $this->assertSame(0, HrSettlement::query()->count());

        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.exits.settlement.calculate', $separation))->assertSessionHas('hr_status');
        $settlement = HrSettlement::query()->sole();

        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.exits.show', $separation))->assertOk()
            ->assertSee('your HR access does not include pay')->assertDontSee(number_format((float) $settlement->net, 2));
        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.exits.settlement.download', $separation))->assertForbidden();
        $this->actingAsStaff($this->gulfHrPay)->get(route('hr.exits.show', $separation))->assertOk()->assertSee(number_format((float) $settlement->net, 2));
        $this->actingAsStaff($this->omanHr)->get(route('hr.exits.show', $separation))->assertForbidden();
    }

    public function test_settings_for_one_country_belong_to_hr_of_that_country_and_group_settings_to_group_hr(): void
    {
        $this->actingAsStaff($this->gulfHrPay)->put(route('hr.exits.auto-disable'), ['enabled' => '1'])->assertForbidden();
        $this->actingAsStaff($this->groupHr)->get(route('hr.exits.index'))->assertOk()->assertSee('auto-disable', false);
    }
}
