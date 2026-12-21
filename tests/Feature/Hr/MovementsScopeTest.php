<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Models\EmployeeMovement;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrCustomField;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Movements follow the HR scope: HR moves only the people it looks after, a transfer into another company is approved
 * by HR of the receiving company, and new pay is seen only by HR whose access includes it.
 */
class MovementsScopeTest extends TestCase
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

        $this->travelTo(CarbonImmutable::parse('2027-03-10 06:00:00', 'UTC'));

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

    /** @param  array<string, mixed>  $with */
    private function raise(User $actor, User $about, array $with = []): TestResponse
    {
        return $this->actingAsStaff($actor)->post(route('hr.movements.store'), $with + [
            'member' => $about->id, 'kind' => 'role_change', 'effective_on' => '2027-04-01', 'reason' => 'Agreed in the review',
            'designation' => 'Senior sales executive',
        ]);
    }

    private function decide(User $actor, EmployeeMovement $movement): TestResponse
    {
        return $this->actingAsStaff($actor)->put(route('hr.movements.decide', $movement), ['action' => 'approve']);
    }

    public function test_hr_moves_only_the_people_it_looks_after(): void
    {
        $this->raise($this->gulfHrNoPay, $this->inOman)->assertForbidden();
        $this->raise($this->gulfHrNoPay, $this->inGulf)->assertRedirect();
        $movement = EmployeeMovement::query()->sole();

        $this->decide($this->omanHr, $movement)->assertForbidden();
        $this->assertSame(EmployeeMovement::PENDING, $movement->fresh()->status);
        $this->decide($this->gulfHrPay, $movement)->assertRedirect();
        $this->assertNotSame(EmployeeMovement::PENDING, $movement->fresh()->status);

        $this->actingAsStaff($this->omanHr)->get(route('hr.movements.index'))->assertOk()
            ->assertViewHas('people', fn ($people): bool => $people->pluck('id')->all() === [$this->inOman->id]);
        $this->actingAsStaff($this->omanHr)->get(route('hr.movements.index', ['member' => $this->inGulf->id]))->assertOk()->assertViewHas('member', null);
    }

    public function test_new_pay_needs_hr_whose_access_includes_pay(): void
    {
        $pay = ['pay_currency' => 'USD', 'pay_basic' => '3500', 'pay_housing' => '1000'];

        $this->raise($this->gulfHrNoPay, $this->inGulf, $pay)->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.movements.index', ['member' => $this->inGulf->id]))->assertOk()
            ->assertViewHas('currentPay', null)->assertSee('your HR access does not include');

        $this->raise($this->gulfHrPay, $this->inGulf, $pay)->assertRedirect();
        $movement = EmployeeMovement::query()->sole();

        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.movements.index'))->assertOk()
            ->assertSee('Your HR access does not include this pay')->assertDontSee('3,500.00');
        $this->decide($this->gulfHrNoPay, $movement)->assertSessionHas('hr_error');
        $this->assertSame(EmployeeMovement::PENDING, $movement->fresh()->status);
        $this->actingAsStaff($this->groupHr)->get(route('hr.movements.index'))->assertOk()->assertSee('3,500.00');
    }

    public function test_a_transfer_into_another_country_is_approved_by_hr_of_the_receiving_company(): void
    {
        $this->raise($this->gulfHrNoPay, $this->inGulf, ['kind' => 'transfer', 'company_id' => $this->oman->id])->assertRedirect();
        $movement = EmployeeMovement::query()->sole();
        $this->assertSame($this->oman->id, (int) $movement->changes['company_id']['to']);

        $this->decide($this->gulfHrPay, $movement)->assertSessionHas('hr_error', fn (string $message): bool => str_contains($message, 'company the person moves to'));
        $this->assertSame(EmployeeMovement::PENDING, $movement->fresh()->status);

        $this->actingAsStaff($this->omanHr)->get(route('hr.movements.index'))->assertOk()->assertSee('Gina Gulf');
        $this->decide($this->omanHr, $movement)->assertRedirect();
        $this->assertNotSame(EmployeeMovement::PENDING, $movement->fresh()->status);
    }

    public function test_an_internal_hire_raised_by_the_receiving_hr_is_approved_by_hr_of_the_sending_company(): void
    {
        $this->raise($this->omanHr, $this->inGulf, ['kind' => 'transfer', 'company_id' => $this->oman->id, 'pay_currency' => 'USD', 'pay_basic' => '3200'])->assertRedirect();
        $movement = EmployeeMovement::query()->sole();

        $this->raise($this->omanHr, $this->inGulf, ['designation' => 'Something else'])->assertForbidden();
        $this->actingAsStaff($this->omanHr)->get(route('hr.movements.index'))->assertOk()->assertSee('Gina Gulf');
        $this->decide($this->gulfHrNoPay, $movement)->assertSessionHas('hr_error');
        $this->decide($this->gulfHrPay, $movement)->assertRedirect()->assertSessionMissing('hr_error');
        $this->assertNotSame(EmployeeMovement::PENDING, $movement->fresh()->status);
    }

    public function test_group_hr_works_on_every_movement_as_before(): void
    {
        $this->raise($this->gulfHrNoPay, $this->inGulf, ['kind' => 'transfer', 'company_id' => $this->oman->id])->assertRedirect();
        $this->decide($this->groupHr, EmployeeMovement::query()->sole())->assertRedirect()->assertSessionMissing('hr_error');

        $this->raise($this->groupHr, $this->inOman)->assertRedirect();
        $this->actingAsStaff($this->groupHr)->get(route('hr.movements.index'))->assertOk()
            ->assertViewHas('people', fn ($people): bool => $people->pluck('id')->contains($this->inGulf->id) && $people->pluck('id')->contains($this->inOman->id));
    }

    public function test_extra_field_definitions_belong_to_hr_of_their_reach(): void
    {
        $field = fn (User $user, array $data): TestResponse => $this->actingAsStaff($user)->post(route('hr.custom-fields.store'), ['type' => 'text', ...$data]);

        $field($this->gulfHrPay, ['label' => 'Shirt size'])->assertForbidden();
        $field($this->gulfHrPay, ['label' => 'Civil ID', 'country' => 'OM'])->assertForbidden();
        $field($this->gulfHrPay, ['label' => 'Oman card', 'company_id' => $this->oman->id])->assertForbidden();
        $field($this->gulfHrPay, ['label' => 'Emirates ID', 'country' => 'AE'])->assertRedirect();
        $field($this->gulfHrPay, ['label' => 'Gulf badge', 'company_id' => $this->gulf->id])->assertRedirect();
        $field($this->groupHr, ['label' => 'Blood group'])->assertRedirect();

        $this->assertEqualsCanonicalizing(['Emirates ID', 'Gulf badge', 'Blood group'], HrCustomField::query()->pluck('label')->all());

        $global = HrCustomField::query()->where('label', 'Blood group')->sole();
        $this->actingAsStaff($this->gulfHrPay)->put(route('hr.custom-fields.update', $global), ['label' => 'Blood type', 'type' => 'text'])->assertForbidden();
        $this->actingAsStaff($this->omanHr)->put(route('hr.people.custom-values', $this->inGulf), ['values' => []])->assertForbidden();
    }
}
