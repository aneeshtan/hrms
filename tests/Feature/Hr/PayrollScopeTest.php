<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrBudget;
use App\Models\HrCompany;
use App\Models\HrPayrollRun;
use App\Models\HrPayrollRunLine;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/** Payroll follows the HR scope and the pay rule: only HR whose access includes pay works on a company's payroll. */
class PayrollScopeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $gulfBranch;

    private HrCompany $oman;

    private User $inGulf;

    private User $inBranch;

    private User $inOman;

    private User $groupHr;

    private User $gulfHrNoPay;

    private User $gulfHrPay;

    private User $omanHr;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-04-10 06:00:00', 'UTC'));

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->gulfBranch = HrCompany::factory()->branchOf($this->gulf)->create(['name' => 'SAMPLE Gulf Abu Dhabi']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);

        $this->inGulf = $this->staffIn($this->gulf, 'Gina Gulf');
        $this->inBranch = $this->staffIn($this->gulfBranch, 'Bilal Branch');
        $this->inOman = $this->staffIn($this->oman, 'Omar Oman');

        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Group HR']);
        $this->gulfHrNoPay = $this->hrFor($this->gulf, false, 'Gulf HR without pay');
        $this->gulfHrPay = $this->hrFor($this->gulf, true, 'Gulf HR with pay');
        $this->omanHr = $this->hrFor($this->oman, true, 'Oman HR');
    }

    private function staffIn(HrCompany $company, string $name): User
    {
        $user = User::factory()->role(Role::Employee)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'joined_on' => '2025-01-01']);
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

    private function payrollRun(HrCompany $company, bool $withBranches = false): HrPayrollRun
    {
        return HrPayrollRun::query()->create(['company_id' => $company->id, 'year' => 2027, 'month' => 3, 'include_branches' => $withBranches, 'prepared_by' => $this->groupHr->id]);
    }

    public function test_group_hr_works_on_every_company_as_before(): void
    {
        foreach ([$this->gulf, $this->oman] as $company) {
            $this->actingAsStaff($this->groupHr)->post(route('hr.payroll.runs.store'), ['company_id' => $company->id, 'month' => '2027-03'])->assertRedirect();
        }

        $this->actingAsStaff($this->groupHr)->get(route('hr.payroll.index'))->assertOk()
            ->assertSee('SAMPLE Gulf')->assertSee('SAMPLE Oman');
        $this->actingAsStaff($this->groupHr)->get(route('hr.payroll.provisions', ['company' => $this->oman->id, 'month' => '2027-03']))->assertOk();
        $this->assertSame(2, HrPayrollRun::query()->count());
    }

    public function test_company_hr_without_pay_is_refused_payroll_and_sees_no_amounts(): void
    {
        $run = $this->payrollRun($this->gulf);

        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.payroll.index'))->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.payroll.runs.show', $run))->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.payroll.runs.export', $run))->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.payroll.provisions', ['company' => $this->gulf->id]))->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.payroll.finance', ['company' => $this->gulf->id]))->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->post(route('hr.payroll.runs.store'), ['company_id' => $this->gulf->id, 'month' => '2027-04'])->assertForbidden();
        $this->assertSame(1, HrPayrollRun::query()->count());
    }

    public function test_company_hr_with_pay_works_only_on_their_company(): void
    {
        $omanRun = $this->payrollRun($this->oman);

        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.payroll.runs.store'), ['company_id' => $this->gulf->id, 'month' => '2027-03'])->assertRedirect();
        $gulfRun = HrPayrollRun::query()->where('company_id', $this->gulf->id)->sole();

        $this->actingAsStaff($this->gulfHrPay)->get(route('hr.payroll.index'))->assertOk()
            ->assertSee('SAMPLE Gulf')->assertDontSee('SAMPLE Oman');
        $this->actingAsStaff($this->gulfHrPay)->get(route('hr.payroll.runs.show', $gulfRun))->assertOk()->assertSee('Gina Gulf');
        $this->actingAsStaff($this->gulfHrPay)->get(route('hr.payroll.runs.show', $omanRun))->assertForbidden();
        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.payroll.runs.check', $omanRun))->assertForbidden();
        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.payroll.runs.store'), ['company_id' => $this->oman->id, 'month' => '2027-04'])->assertForbidden();
        $this->actingAsStaff($this->gulfHrPay)->get(route('hr.payroll.provisions', ['company' => $this->oman->id]))->assertForbidden();
        $this->actingAsStaff($this->gulfHrPay)->get(route('hr.payroll.finance', ['company' => $this->oman->id]))->assertForbidden();
        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.payroll.budgets.store'), ['year' => 2027, 'company_id' => $this->oman->id, 'headcount' => 3, 'annual_cost' => 1000])->assertForbidden();

        $omanBudget = HrBudget::query()->create(['year' => 2027, 'company_id' => $this->oman->id, 'headcount' => 1, 'annual_cost' => '1000.00', 'currency' => 'USD']);
        $this->actingAsStaff($this->gulfHrPay)->delete(route('hr.payroll.budgets.destroy', $omanBudget))->assertForbidden();
        $this->assertNotNull($omanBudget->fresh());
    }

    public function test_the_check_request_goes_to_hr_of_the_company_only(): void
    {
        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.payroll.runs.store'), ['company_id' => $this->gulf->id, 'month' => '2027-03'])->assertRedirect();

        $this->assertSame(0, $this->omanHr->notifications()->count());
        $this->assertSame(1, $this->groupHr->notifications()->count());
        $this->assertSame(0, $this->gulfHrPay->notifications()->count());
        $this->assertSame(0, $this->gulfHrNoPay->notifications()->count(), 'HR without pay cannot check the run, so is not asked.');
    }

    public function test_a_run_takes_in_its_branches_only_when_asked_and_nobody_is_paid_twice(): void
    {
        $this->actingAsStaff($this->groupHr)->post(route('hr.payroll.runs.store'), ['company_id' => $this->gulf->id, 'month' => '2027-03'])->assertRedirect();
        $alone = HrPayrollRun::query()->where('company_id', $this->gulf->id)->sole();
        $this->assertSame([$this->inGulf->id], $alone->lines()->pluck('user_id')->all());
        $this->assertFalse((bool) $alone->include_branches);

        $this->actingAsStaff($this->groupHr)->post(route('hr.payroll.runs.store'), ['company_id' => $this->gulfBranch->id, 'month' => '2027-03'])->assertRedirect();
        $alone->delete();

        $this->actingAsStaff($this->groupHr)->post(route('hr.payroll.runs.store'), ['company_id' => $this->gulf->id, 'month' => '2027-03', 'include_branches' => '1'])->assertRedirect();
        $withBranches = HrPayrollRun::query()->where('company_id', $this->gulf->id)->sole();
        $this->assertTrue((bool) $withBranches->include_branches);
        $this->assertSame([$this->inGulf->id], $withBranches->lines()->pluck('user_id')->all(), 'The branch has its own run this month, so its people stay there.');

        HrPayrollRun::query()->where('company_id', $this->gulfBranch->id)->delete();
        $this->actingAsStaff($this->groupHr)->post(route('hr.payroll.runs.assemble', $withBranches))->assertRedirect();
        $this->assertEqualsCanonicalizing([$this->inGulf->id, $this->inBranch->id], $withBranches->lines()->pluck('user_id')->all());
        $this->assertSame(1, HrPayrollRunLine::query()->where('user_id', $this->inBranch->id)->count());
    }

    public function test_a_viewer_reads_no_payroll(): void
    {
        $manager = User::factory()->role(Role::Employee)->create();
        HrAccessGrant::factory()->holder($manager)->country('AE')->viewer()->seesPay()->create();

        $this->actingAsStaff($manager)->get(route('hr.payroll.index'))->assertForbidden();
        $this->actingAsStaff($manager)->get(route('hr.payroll.runs.show', $this->payrollRun($this->gulf)))->assertForbidden();
    }
}
