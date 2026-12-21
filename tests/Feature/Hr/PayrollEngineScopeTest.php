<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Payroll\PayrollRuns;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrLoan;
use App\Models\HrPayComponent;
use App\Models\HrPayrollRun;
use App\Models\HrPayrollRunLine;
use App\Models\HrPayStructure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * The payroll engine follows the HR scope and the pay rule: company HR never sees or changes another company's
 * components, runs, loans, structures, bank files or payslips; HR without the pay flag sees none of it; and a person
 * opens only their own payslip.
 */
class PayrollEngineScopeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $oman;

    private User $inGulf;

    private User $otherInGulf;

    private User $inOman;

    private User $groupHr;

    private User $gulfHrNoPay;

    private User $gulfHrPay;

    private HrPayrollRun $omanRun;

    private HrPayrollRun $gulfRun;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-04-10 06:00:00', 'UTC'));

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE', 'currency' => 'AED', 'payroll_engine' => true]);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM', 'currency' => 'OMR', 'payroll_engine' => true]);

        $this->inGulf = $this->staffIn($this->gulf, 'Gina Gulf', 'G-1');
        $this->otherInGulf = $this->staffIn($this->gulf, 'Gus Gulf', 'G-2');
        $this->inOman = $this->staffIn($this->oman, 'Omar Oman', 'O-1');

        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Group HR']);
        $this->gulfHrNoPay = $this->hrFor($this->gulf, false, 'Gulf HR without pay');
        $this->gulfHrPay = $this->hrFor($this->gulf, true, 'Gulf HR with pay');

        $runs = app(PayrollRuns::class);
        $this->gulfRun = $runs->open($this->gulf, 2027, 3, $this->groupHr);
        $this->omanRun = $runs->open($this->oman, 2027, 3, $this->groupHr);
    }

    private function staffIn(HrCompany $company, string $name, string $number): User
    {
        $user = User::factory()->role(Role::Employee)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'employee_no' => $number, 'joined_on' => '2025-01-01']);
        EmployeePay::factory()->create(['user_id' => $user->id, 'currency' => $company->currency, 'basic' => '3000.00', 'housing' => '1000.00']);

        return $user;
    }

    private function hrFor(HrCompany $company, bool $seesPay, string $name): User
    {
        $hr = User::factory()->role(Role::HumanResources)->create(['name' => $name]);
        $grant = HrAccessGrant::factory()->holder($hr)->company($company);
        ($seesPay ? $grant->seesPay() : $grant)->create();

        return $hr;
    }

    private function lineOf(HrPayrollRun $run, User $person): HrPayrollRunLine
    {
        return HrPayrollRunLine::query()->where('run_id', $run->id)->where('user_id', $person->id)->sole();
    }

    private function approve(HrPayrollRun $run): void
    {
        $run->update(['status' => HrPayrollRun::CHECKED, 'checked_by' => $this->groupHr->id]);
    }

    public function test_company_hr_with_pay_works_only_on_their_company(): void
    {
        $omanComponent = HrPayComponent::query()->where('company_id', $this->oman->id)->where('code', 'BASIC')->sole();
        $omanLoan = HrLoan::factory()->create(['user_id' => $this->inOman->id, 'currency' => 'OMR', 'prepared_by' => $this->groupHr->id]);
        $gulfLoan = HrLoan::factory()->create(['user_id' => $this->inGulf->id, 'currency' => 'AED', 'prepared_by' => $this->groupHr->id, 'reason' => 'Gulf rent deposit']);
        $this->approve($this->omanRun);
        $this->approve($this->gulfRun);

        $this->actingAsStaff($this->gulfHrPay)->get(route('hr.payroll.components', ['company' => $this->gulf->id]))->assertOk()->assertSee('Basic salary');
        $this->actingAsStaff($this->gulfHrPay)->get(route('hr.payroll.components', ['company' => $this->oman->id]))->assertForbidden();
        $this->actingAsStaff($this->gulfHrPay)->get(route('hr.payroll.components'))->assertOk()->assertDontSee('SAMPLE Oman');
        $this->actingAsStaff($this->gulfHrPay)->put(route('hr.payroll.components.update', $omanComponent), ['name' => 'Taken', 'wps_part' => 'fixed'])->assertForbidden();
        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.payroll.components.store'), ['company_id' => $this->oman->id, 'code' => 'X1', 'name' => 'X', 'kind' => 'earning', 'method' => 'fixed', 'recurrence' => 'recurring', 'wps_part' => 'fixed'])->assertForbidden();
        $this->actingAsStaff($this->gulfHrPay)->put(route('hr.payroll.settings.update', $this->oman), ['payroll_engine' => 0])->assertForbidden();
        $this->assertSame('Basic salary', $omanComponent->refresh()->name);
        $this->assertTrue($this->oman->refresh()->payroll_engine);

        $this->actingAsStaff($this->gulfHrPay)->get(route('hr.payroll.loans'))->assertOk()->assertSee('Gulf rent deposit')->assertDontSee('Omar Oman');
        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.payroll.loans.approve', $omanLoan))->assertForbidden();
        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.payroll.loans.store'), ['user_id' => $this->inOman->id, 'kind' => 'loan', 'amount' => 100, 'instalments' => 1, 'starts_on' => '2027-04', 'reason' => 'X'])->assertForbidden();
        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.payroll.loans.approve', $gulfLoan))->assertSessionHas('hr_status');
        $this->assertSame(HrLoan::PROPOSED, $omanLoan->refresh()->status);

        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.payroll.structures.store', $this->inOman), ['effective_on' => '2027-01-01', 'currency' => 'OMR', 'reason' => 'X'])->assertForbidden();
        $this->assertSame(0, HrPayStructure::query()->count());

        foreach (['hr.payroll.runs.wps', 'hr.payroll.runs.advice', 'hr.payroll.runs.journal'] as $route) {
            $this->actingAsStaff($this->gulfHrPay)->get(route($route, $this->omanRun))->assertForbidden();
            $this->actingAsStaff($this->gulfHrPay)->get(route($route, $this->gulfRun))->assertStatus($route === 'hr.payroll.runs.wps' ? 302 : 200);
        }

        $this->actingAsStaff($this->gulfHrPay)->get(route('hr.payslips.show', $this->lineOf($this->omanRun, $this->inOman)))->assertForbidden();
        $this->actingAsStaff($this->gulfHrPay)->get(route('hr.payslips.show', $this->lineOf($this->gulfRun, $this->inGulf)))->assertOk();
        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.payroll.off-cycle.store'), ['company_id' => $this->oman->id, 'month' => '2027-03', 'title' => 'Bonus', 'employee_nos' => 'O-1'])->assertForbidden();
    }

    public function test_hr_without_the_pay_flag_sees_none_of_it(): void
    {
        $gulfLoan = HrLoan::factory()->create(['user_id' => $this->inGulf->id, 'currency' => 'AED', 'prepared_by' => $this->groupHr->id]);
        $this->approve($this->gulfRun);
        $component = HrPayComponent::query()->where('company_id', $this->gulf->id)->where('code', 'BASIC')->sole();

        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.payroll.components'))->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.payroll.components', ['company' => $this->gulf->id]))->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->put(route('hr.payroll.components.update', $component), ['name' => 'Taken', 'wps_part' => 'fixed'])->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.payroll.loans'))->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->post(route('hr.payroll.loans.approve', $gulfLoan))->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->post(route('hr.payroll.structures.store', $this->inGulf), ['effective_on' => '2027-01-01', 'currency' => 'AED', 'reason' => 'X'])->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.payroll.runs.advice', $this->gulfRun))->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.payroll.runs.journal', $this->gulfRun))->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.payslips.show', $this->lineOf($this->gulfRun, $this->inGulf)))->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.people.file', $this->inGulf))->assertOk()->assertDontSee('Pay structure')->assertDontSee('Payslips');
        $this->assertSame(HrLoan::PROPOSED, $gulfLoan->refresh()->status);
    }

    public function test_a_person_opens_only_their_own_released_payslip(): void
    {
        $this->gulfRun->update(['status' => HrPayrollRun::SENT, 'payslips_released_at' => now()]);
        $own = $this->lineOf($this->gulfRun, $this->inGulf);
        $colleague = $this->lineOf($this->gulfRun, $this->otherInGulf);

        $this->actingAsStaff($this->inGulf)->get(route('hr.payslips.show', $own))->assertOk()->assertSee('Gina Gulf');
        $this->actingAsStaff($this->inGulf)->get(route('hr.payslips.show', $colleague))->assertForbidden();
        $this->actingAsStaff($this->inGulf)->get(route('hr.payslips.show', $this->lineOf($this->omanRun, $this->inOman)))->assertForbidden();
        $this->actingAsStaff($this->inOman)->get(route('hr.payslips.show', $this->lineOf($this->omanRun, $this->inOman)))->assertForbidden();
        $this->actingAsStaff($this->groupHr)->get(route('hr.payslips.show', $this->lineOf($this->omanRun, $this->inOman)))->assertOk();
        $this->actingAsStaff($this->inGulf)->get(route('hr.people.file', $this->inGulf))->assertOk()->assertSee('Payslips')->assertSee(route('hr.payslips.show', $own))->assertDontSee(route('hr.payslips.show', $colleague));
    }
}
