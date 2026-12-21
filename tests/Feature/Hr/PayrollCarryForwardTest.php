<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Payroll\FinanceHandoff;
use App\Hr\Payroll\PayrollRuns;
use App\Hr\Payroll\Provisions;
use App\Hr\Rewards\CsvSheet;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrAttendanceDay;
use App\Models\HrBonusLine;
use App\Models\HrBonusRun;
use App\Models\HrCompany;
use App\Models\HrExpenseClaim;
use App\Models\HrPayrollRun;
use App\Models\HrPayrollRunLine;
use App\Models\HrProvisionSnapshot;
use App\Models\HrSeparation;
use App\Models\HrSettlement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Review fixes: a bonus in another currency, items approved after their month's run was sent, provisions across a missing snapshot, CSV formulas. */
class PayrollCarryForwardTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $secondHr;

    private User $staff;

    private User $leaver;

    private User $labourer;

    private HrCompany $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-06-10 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->secondHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Huda HR']);
        $this->staff = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff']);
        $this->leaver = User::factory()->role(Role::Employee)->create(['name' => 'Leo Leaver', 'is_active' => false]);
        $this->labourer = User::factory()->role(Role::Employee)->create(['name' => 'Lina Labour']);
        $this->company = HrCompany::factory()->create(['name' => 'Westwind Gulf', 'country' => 'AE', 'currency' => 'USD']);

        EmployeeProfile::factory()->create(['user_id' => $this->staff->id, 'company_id' => $this->company->id, 'joined_on' => '2025-01-06']);
        EmployeeProfile::factory()->create(['user_id' => $this->leaver->id, 'company_id' => $this->company->id, 'joined_on' => '2024-01-01', 'left_on' => '2027-03-10']);
        EmployeeProfile::factory()->create(['user_id' => $this->labourer->id, 'company_id' => $this->company->id, 'joined_on' => '2025-01-06', 'employment_type' => 'labour']);

        foreach ([$this->staff, $this->leaver, $this->labourer] as $person) {
            EmployeePay::factory()->create(['user_id' => $person->id, 'basic' => '3000.00', 'housing' => '1000.00']);
        }
    }

    private function openRun(string $month): HrPayrollRun
    {
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.runs.store'), ['company_id' => $this->company->id, 'month' => $month])->assertRedirect();
        [$year, $number] = array_map('intval', explode('-', $month));

        return HrPayrollRun::query()->where('year', $year)->where('month', $number)->sole();
    }

    private function line(HrPayrollRun $run, User $person): HrPayrollRunLine
    {
        return HrPayrollRunLine::query()->where('run_id', $run->id)->where('user_id', $person->id)->sole();
    }

    private function bonus(string $payOn, string $amount, string $currency = 'USD'): HrBonusLine
    {
        $run = HrBonusRun::query()->create(['year' => 2026, 'basis' => 'basic', 'joined_before' => '2026-10-01', 'pay_on' => $payOn, 'multipliers' => [], 'status' => HrBonusRun::APPROVED]);

        return HrBonusLine::query()->create(['bonus_run_id' => $run->id, 'user_id' => $this->staff->id, 'eligible' => true, 'currency' => $currency, 'base_amount' => '3000.00', 'amount' => $amount]);
    }

    private function send(HrPayrollRun $run): void
    {
        $this->actingAsStaff($this->secondHr)->post(route('hr.payroll.runs.check', $run))->assertSessionHas('hr_status');
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.runs.sent', $run), ['note' => 'Emailed to the provider'])->assertSessionHas('hr_status');
    }

    public function test_a_bonus_in_another_currency_is_left_out_of_the_totals_with_a_warning(): void
    {
        $this->bonus('2027-03-20', '1000.00', 'AED');
        $run = $this->openRun('2027-03');

        $line = $this->line($run, $this->staff);
        $this->assertSame('0.00', $line->bonus);
        $this->assertStringContainsString('Bonus of AED 1,000.00 is in another currency and is not included; pay it separately or record it in USD.', implode(' ', $line->workingSteps()));
        $this->assertTrue(PayrollRuns::hasOtherCurrencyBonus($line));
        $this->assertSame(0, DB::table(PayrollRuns::ITEMS)->count());

        $this->actingAsStaff($this->hr)->get(route('hr.payroll.runs.show', $run))->assertOk()->assertSee('1 bonus is in another currency');
    }

    public function test_items_approved_after_their_months_run_was_sent_are_brought_forward_once(): void
    {
        $march = $this->openRun('2027-03');
        $this->send($march);

        $bonus = $this->bonus('2027-03-20', '6000.00');
        $separation = HrSeparation::factory()->accepted('2027-03-10')->create(['user_id' => $this->leaver->id]);
        HrSettlement::factory()->create([
            'hr_separation_id' => $separation->id, 'user_id' => $this->leaver->id, 'status' => HrSettlement::FINALISED,
            'left_on' => '2027-03-10', 'net' => '12345.67', 'reference' => 'FS-2027-0001', 'finalised_at' => now(),
        ]);
        HrExpenseClaim::factory()->create([
            'user_id' => $this->staff->id, 'status' => HrExpenseClaim::APPROVED, 'payment_method' => HrExpenseClaim::PAID_WITH_SALARY,
            'payment_month' => '2027-03-01', 'payable' => '250.00', 'pay_currency' => 'USD',
        ]);
        HrAttendanceDay::factory()->create([
            'user_id' => $this->labourer->id, 'work_date' => '2027-03-15', 'overtime_minutes' => 120,
            'overtime_approved_minutes' => 90, 'overtime_decided_at' => now(), 'overtime_decided_by' => $this->hr->id,
        ]);

        $april = $this->openRun('2027-04');

        $staffLine = $this->line($april, $this->staff);
        $this->assertSame('6000.00', $staffLine->bonus);
        $this->assertStringContainsString('paid on 20 Mar 2027: USD 6,000.00, brought forward from March 2027.', implode(' ', $staffLine->workingSteps()));
        $this->assertSame('250.00', $staffLine->expenses);
        $this->assertStringContainsString('brought forward from March 2027', implode(' ', array_filter($staffLine->workingSteps(), fn (string $step): bool => str_contains($step, 'expense claim'))));

        $leaverLine = $this->line($april, $this->leaver);
        $this->assertSame('12345.67', $leaverLine->settlement);
        $this->assertSame('0.00', $leaverLine->gross);
        $this->assertStringContainsString('net USD 12,345.67, brought forward from March 2027.', implode(' ', $leaverLine->workingSteps()));

        $this->assertSame('1.50', $this->line($april, $this->labourer)->overtime_hours);
        $this->assertSame(4, DB::table(PayrollRuns::ITEMS)->where('run_id', $april->id)->count());
        $this->assertSame($april->id, (int) DB::table(PayrollRuns::ITEMS)->where('source_type', PayrollRuns::ITEM_BONUS)->where('source_id', $bonus->id)->value('run_id'));

        $this->actingAsStaff($this->hr)->post(route('hr.payroll.runs.assemble', $april))->assertSessionHas('hr_status');
        $this->assertSame('6000.00', $this->line($april, $this->staff)->bonus);
        $this->assertSame(4, DB::table(PayrollRuns::ITEMS)->count());

        $may = $this->openRun('2027-05');
        $this->assertSame('0.00', $this->line($may, $this->staff)->bonus);
        $this->assertSame('0.00', $this->line($may, $this->staff)->expenses);
        $this->assertSame('0.00', $this->line($may, $this->labourer)->overtime_hours);
        $this->assertFalse(HrPayrollRunLine::query()->where('run_id', $may->id)->where('user_id', $this->leaver->id)->exists());
        $this->assertSame(4, DB::table(PayrollRuns::ITEMS)->count());
    }

    public function test_nothing_before_the_companys_first_run_is_brought_forward(): void
    {
        $this->bonus('2027-02-20', '777.00');

        $march = $this->openRun('2027-03');

        $this->assertSame('0.00', $this->line($march, $this->staff)->bonus);
    }

    public function test_the_finance_hand_off_needs_the_snapshots_of_the_month_and_the_month_before(): void
    {
        $snapshot = fn (string $month) => $this->actingAsStaff($this->hr)->from(route('hr.payroll.provisions'))
            ->post(route('hr.payroll.provisions.snapshot'), ['company_id' => $this->company->id, 'month' => $month])->assertSessionHas('hr_status');
        $finance = app(FinanceHandoff::class);
        $provisions = app(Provisions::class);

        $this->openRun('2027-03');
        $snapshot('2027-01');

        $this->assertSame('Take the March 2027 snapshot first. Provisions are left out of the hand-off until it is kept.', $finance->provisionsStatus($this->company, 2027, 3)['message']);
        $this->assertSame([], $provisions->movementByCostCentre($this->company, 2027, 3));

        $snapshot('2027-03');
        $status = $finance->provisionsStatus($this->company, 2027, 3);
        $this->assertFalse($status['ready']);
        $this->assertSame('Take the February 2027 snapshot first. Provisions are left out of the hand-off until it is kept.', $status['message']);
        $this->assertSame([], $provisions->movementByCostCentre($this->company, 2027, 3));
        $this->assertNull($finance->summary($this->company, 2027, 3)[0]['provisions']);

        $csv = $this->actingAsStaff($this->hr)->get(route('hr.payroll.finance.export', ['company' => $this->company->id, 'month' => '2027-03']))->assertOk()->streamedContent();
        $row = str_getcsv(explode("\n", trim($csv))[1], ',', '"', '');
        $this->assertSame('', $row[array_search('provisions_movement', FinanceHandoff::COLUMNS, true)]);
        $this->actingAsStaff($this->hr)->get(route('hr.payroll.finance', ['company' => $this->company->id, 'month' => '2027-03']))->assertOk()
            ->assertSee('Take the February 2027 snapshot first.');

        $snapshot('2027-02');
        $this->assertTrue($finance->provisionsStatus($this->company, 2027, 3)['ready']);
        $march = HrProvisionSnapshot::query()->where('month', 3)->get()->sum(fn (HrProvisionSnapshot $row): float => $row->total());
        $february = HrProvisionSnapshot::query()->where('month', 2)->get()->sum(fn (HrProvisionSnapshot $row): float => $row->total());
        $this->assertEqualsWithDelta($march - $february, array_sum($provisions->movementByCostCentre($this->company, 2027, 3)), 0.02);
    }

    public function test_the_first_snapshot_hands_over_the_whole_opening_balance(): void
    {
        $this->actingAsStaff($this->hr)->from(route('hr.payroll.provisions'))
            ->post(route('hr.payroll.provisions.snapshot'), ['company_id' => $this->company->id, 'month' => '2027-03'])->assertSessionHas('hr_status');

        $status = app(Provisions::class)->handoffStatus($this->company, 2027, 3);
        $this->assertTrue($status['ready']);
        $this->assertTrue($status['opening']);

        $balance = HrProvisionSnapshot::query()->get()->sum(fn (HrProvisionSnapshot $row): float => $row->total());
        $this->assertGreaterThan(0, $balance);
        $this->assertEqualsWithDelta($balance, array_sum(app(Provisions::class)->movementByCostCentre($this->company, 2027, 3)), 0.02);
    }

    public function test_csv_cells_that_a_spreadsheet_would_read_as_a_formula_are_escaped_but_negative_numbers_are_kept(): void
    {
        $csv = CsvSheet::write(['a', 'b', 'c', 'd', 'e', 'f'], [['-2+3*cmd', "\tx", "\rx", '-123.45', '=1+1', '-1']]);
        $row = str_getcsv(explode("\n", $csv, 2)[1], ',', '"', '');

        $this->assertSame(["'-2+3*cmd", "'\tx", "'\rx", '-123.45', "'=1+1", '-1'], array_slice($row, 0, 6));
    }
}
