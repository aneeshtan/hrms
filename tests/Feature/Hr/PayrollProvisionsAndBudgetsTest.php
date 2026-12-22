<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Payroll\FinanceHandoff;
use App\Hr\Payroll\Provisions;
use App\Models\AuditLog;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrBudget;
use App\Models\HrCompany;
use App\Models\HrCostCentre;
use App\Models\HrProvisionSnapshot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Provisions for gratuity and leave with month-end snapshots, the Finance hand-off by cost centre, and budgets against actual. */
class PayrollProvisionsAndBudgetsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $secondHr;

    private User $staff;

    private User $joiner;

    private User $leaver;

    private HrCompany $company;

    private HrCostCentre $centre;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-04-10 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->secondHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Huda HR']);
        $this->staff = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff']);
        $this->joiner = User::factory()->role(Role::Employee)->create(['name' => 'Jana Joiner']);
        $this->leaver = User::factory()->role(Role::Employee)->create(['name' => 'Leo Leaver']);
        $this->company = HrCompany::factory()->create(['name' => 'Westwind Gulf', 'country' => 'AE', 'currency' => 'USD']);
        $this->centre = HrCostCentre::factory()->create(['code' => 'OPS', 'name' => 'Operations', 'gl_code' => '6100', 'company_id' => $this->company->id]);

        EmployeeProfile::factory()->create(['user_id' => $this->staff->id, 'company_id' => $this->company->id, 'cost_centre_id' => $this->centre->id, 'joined_on' => '2025-01-06']);
        EmployeeProfile::factory()->create(['user_id' => $this->joiner->id, 'company_id' => $this->company->id, 'joined_on' => '2027-03-16']);
        EmployeeProfile::factory()->create(['user_id' => $this->leaver->id, 'company_id' => $this->company->id, 'joined_on' => '2024-01-01', 'left_on' => '2027-03-10']);
        EmployeePay::factory()->create(['user_id' => $this->staff->id, 'basic' => '3000.00', 'housing' => '1000.00']);
        EmployeePay::factory()->create(['user_id' => $this->joiner->id, 'effective_on' => '2027-03-16', 'basic' => '3000.00', 'housing' => '1000.00']);
        EmployeePay::factory()->create(['user_id' => $this->leaver->id, 'basic' => '3000.00', 'housing' => '1000.00']);
    }

    private function snapshot(User $actor, string $month): TestResponse
    {
        return $this->actingAsStaff($actor)->from(route('hr.payroll.provisions'))->post(route('hr.payroll.provisions.snapshot'), ['company_id' => $this->company->id, 'month' => $month]);
    }

    public function test_provisions_use_the_settlement_maths_and_show_the_movement_against_the_previous_snapshot(): void
    {
        $this->snapshot($this->staff, '2027-02')->assertForbidden();
        $this->snapshot($this->hr, '2027-04')->assertSessionHas('hr_error');
        $this->snapshot($this->hr, '2027-02')->assertSessionHas('hr_status');
        $this->snapshot($this->hr, '2027-02')->assertSessionHas('hr_status');

        $february = HrProvisionSnapshot::query()->where('year', 2027)->where('month', 2)->get()->keyBy('user_id');
        $this->assertCount(2, $february);
        $this->assertSame('4449.21', $february[$this->staff->id]->gratuity);
        $this->assertSame(2.1479, $february[$this->staff->id]->service_years);
        $this->assertNotSame('4449.21', DB::table('hr_provision_snapshots')->where('id', $february[$this->staff->id]->id)->value('gratuity'));
        $this->assertGreaterThan(0, (float) $february[$this->staff->id]->leave);

        $march = app(Provisions::class)->forMonth($this->company, 2027, 3);
        $rows = collect($march['rows'])->keyBy(fn (array $row): int => $row['user']->id);

        $this->assertSame('AE', $march['country']);
        $this->assertSame('February 2027', $march['previous']);
        $this->assertFalse($rows->has($this->leaver->id));
        $this->assertSame(4624.77, $rows[$this->staff->id]['gratuity']);
        $this->assertSame(0.0, $rows[$this->joiner->id]['gratuity']);
        $this->assertSame(round($rows[$this->staff->id]['total'] - $february[$this->staff->id]->total(), 2), $rows[$this->staff->id]['movement']);

        $before = round($february->sum(fn (HrProvisionSnapshot $snapshot): float => $snapshot->total()), 2);
        $usd = $march['totals']['USD'];
        $this->assertSame($before, $usd['previous']);
        $this->assertSame(round($usd['total'] - $before, 2), $usd['movement']);
        $this->assertSame(round($rows->sum('total'), 2), $usd['total']);

        $this->actingAsStaff($this->hr)->get(route('hr.payroll.provisions', ['company' => $this->company->id, 'month' => '2027-03']))->assertOk()
            ->assertSee('Movement is against the snapshot of February 2027.')->assertSee('4,624.77')->assertSee('Take month-end snapshot');
        $this->assertTrue(AuditLog::query()->where('action', 'hr_provisions_snapshot_taken')->exists());
    }

    public function test_the_finance_hand_off_groups_cost_by_cost_centre_with_its_gl_code_and_is_audited(): void
    {
        $this->snapshot($this->hr, '2027-02')->assertSessionHas('hr_status');
        $this->snapshot($this->hr, '2027-03')->assertSessionHas('hr_status');
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.runs.store'), ['company_id' => $this->company->id, 'month' => '2027-03'])->assertRedirect();

        $rows = collect(app(FinanceHandoff::class)->summary($this->company, 2027, 3))->keyBy(fn (array $row): string => (string) $row['cost_centre']?->code);
        $this->assertSame(1, $rows['OPS']['headcount']);
        $this->assertSame(4000.0, $rows['OPS']['gross']);
        $this->assertSame(2, $rows['']['headcount']);
        $this->assertSame(3354.84, $rows['']['gross']);
        $this->assertLessThan(0, $rows['']['provisions'], 'The leaver\'s provisions are released.');
        $this->assertGreaterThan(0, $rows['OPS']['provisions']);

        $this->actingAsStaff($this->staff)->get(route('hr.payroll.finance.export', ['company' => $this->company->id, 'month' => '2027-03']))->assertForbidden();
        $csv = $this->actingAsStaff($this->hr)->get(route('hr.payroll.finance.export', ['company' => $this->company->id, 'month' => '2027-03']))->assertOk()->streamedContent();
        $this->assertStringContainsString(implode(',', FinanceHandoff::COLUMNS), $csv);
        $this->assertStringContainsString('"Westwind Gulf",2027-03,OPS,Operations,6100,USD,1,4000.00,', $csv);
        $this->assertTrue(AuditLog::query()->where('action', 'hr_sensitive_exported')->where('entity_type', 'hr_company')->exists());

        $this->actingAsStaff($this->hr)->from(route('hr.payroll.finance'))->get(route('hr.payroll.finance.export', ['company' => $this->company->id, 'month' => '2027-05']))->assertSessionHas('hr_error');
        $this->actingAsStaff($this->hr)->get(route('hr.payroll.finance', ['company' => $this->company->id, 'month' => '2027-03']))->assertOk()
            ->assertSee('OPS Operations')->assertSee('6100')->assertSee('Download the file for Finance');
    }

    public function test_a_refused_finance_export_returns_to_the_finance_page_and_never_to_the_referer(): void
    {
        $response = $this->actingAsStaff($this->hr)
            ->withHeader('Referer', 'https://evil.example/sign-in')
            ->get(route('hr.payroll.finance.export', ['company' => $this->company->id, 'month' => '2027-05']));

        $response->assertRedirect(route('hr.payroll.finance', ['company' => $this->company->id, 'month' => '2027-05']));
        $response->assertSessionHas('hr_error');
    }

    public function test_a_budget_is_set_against_the_actual_cost_and_headcount_of_the_year_so_far(): void
    {
        foreach (['2027-01', '2027-02'] as $month) {
            $this->actingAsStaff($this->hr)->post(route('hr.payroll.runs.store'), ['company_id' => $this->company->id, 'month' => $month])->assertRedirect();
        }

        $this->actingAsStaff($this->staff)->post(route('hr.payroll.budgets.store'), ['year' => 2027, 'company_id' => $this->company->id, 'headcount' => 3, 'annual_cost' => 120000])->assertForbidden();
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.budgets.store'), ['year' => 2027, 'company_id' => $this->company->id, 'headcount' => 3, 'annual_cost' => -1])->assertSessionHasErrors('annual_cost');
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.budgets.store'), ['year' => 2027, 'company_id' => $this->company->id, 'headcount' => 3, 'annual_cost' => 100000, 'currency' => 'USD'])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.budgets.store'), ['year' => 2027, 'company_id' => $this->company->id, 'headcount' => 3, 'annual_cost' => 120000, 'currency' => 'USD'])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.budgets.store'), ['year' => 2027, 'company_id' => $this->company->id, 'cost_centre_id' => $this->centre->id, 'headcount' => 1, 'annual_cost' => 60000])->assertSessionHas('hr_status');

        $elsewhere = HrCostCentre::factory()->create(['company_id' => HrCompany::factory()->create()->id]);
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.budgets.store'), ['year' => 2027, 'company_id' => $this->company->id, 'cost_centre_id' => $elsewhere->id, 'headcount' => 1, 'annual_cost' => 1])->assertSessionHas('hr_error');
        $this->assertSame(2, HrBudget::query()->count());

        $result = collect(app(FinanceHandoff::class)->budgetVsActual(2027, $this->company->id))->keyBy(fn (array $row): string => (string) $row['budget']->costCentre?->code);

        $whole = $result[''];
        $this->assertSame('120000.00', $whole['budget']->annual_cost);
        $this->assertSame(2, $whole['months']);
        $this->assertSame(20000.0, $whole['budget_to_date']);
        $this->assertSame(16000.0, $whole['actual_cost']);
        $this->assertSame(2, $whole['actual_headcount']);
        $this->assertSame(4000.0, $whole['difference']);

        $ops = $result['OPS'];
        $this->assertSame(10000.0, $ops['budget_to_date']);
        $this->assertSame(8000.0, $ops['actual_cost']);
        $this->assertSame(1, $ops['actual_headcount']);

        $this->actingAsStaff($this->hr)->get(route('hr.payroll.index', ['year' => 2027]))->assertOk()
            ->assertSee('Headcount and cost budgets 2027')->assertSee('120,000.00')->assertSee('20,000.00')->assertSee('16,000.00');

        $this->actingAsStaff($this->hr)->delete(route('hr.payroll.budgets.destroy', $ops['budget']))->assertSessionHas('hr_status');
        $this->assertSame(1, HrBudget::query()->count());
    }
}
