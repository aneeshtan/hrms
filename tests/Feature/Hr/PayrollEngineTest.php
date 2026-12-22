<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\LeaveType;
use App\Hr\Payroll\BankFiles;
use App\Hr\Payroll\Loans;
use App\Hr\Reports\EmployeeMaster;
use App\Models\AuditLog;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrCostCentre;
use App\Models\HrLoan;
use App\Models\HrPayComponent;
use App\Models\HrPayrollRun;
use App\Models\HrPayrollRunLine;
use App\Models\HrPayStructure;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The payroll engine: components, pay structures, gross to net in a run, loans, shortfalls, off-cycle runs, payslips and bank files. */
class PayrollEngineTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const IBAN = 'AE070331234567890123456';

    private User $hr;

    private User $secondHr;

    private User $staff;

    private User $joiner;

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
        $this->company = HrCompany::factory()->create([
            'name' => 'Westwind Gulf', 'country' => 'AE', 'currency' => 'AED',
            'payroll_engine' => true, 'wps_employer_id' => '1234567890123', 'wps_bank_code' => '600310101',
        ]);
        $this->centre = HrCostCentre::factory()->create(['code' => 'OPS', 'name' => 'Operations', 'gl_code' => '6100', 'company_id' => $this->company->id]);

        EmployeeProfile::factory()->create([
            'user_id' => $this->staff->id, 'company_id' => $this->company->id, 'cost_centre_id' => $this->centre->id, 'employee_no' => 'WG-001', 'joined_on' => '2025-01-06',
            'iban' => self::IBAN, 'bank_routing_code' => '803320101', 'labour_card_no' => '12345678901234', 'bank_name' => 'SAMPLE Bank',
        ]);
        EmployeeProfile::factory()->create(['user_id' => $this->joiner->id, 'company_id' => $this->company->id, 'employee_no' => 'WG-002', 'joined_on' => '2027-03-16']);
        EmployeePay::factory()->create(['user_id' => $this->staff->id, 'currency' => 'AED', 'basic' => '3000.00', 'housing' => '1000.00']);
        EmployeePay::factory()->create(['user_id' => $this->joiner->id, 'currency' => 'AED', 'effective_on' => '2027-03-16', 'basic' => '3000.00', 'housing' => '1000.00']);
    }

    private function openRun(string $month = '2027-03'): HrPayrollRun
    {
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.runs.store'), ['company_id' => $this->company->id, 'month' => $month])->assertRedirect();
        [$year, $number] = array_map('intval', explode('-', $month));

        return HrPayrollRun::query()->where('company_id', $this->company->id)->where('year', $year)->where('month', $number)->where('off_cycle_no', 0)->sole();
    }

    private function pay(HrPayrollRun $run): HrPayrollRun
    {
        $this->actingAsStaff($this->secondHr)->post(route('hr.payroll.runs.check', $run))->assertSessionHas('hr_status');
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.runs.sent', $run), ['note' => 'WPS file uploaded to the bank.'])->assertSessionHas('hr_status');

        return $run->refresh();
    }

    /** @return array<string, mixed> */
    private function calc(User $person, HrPayrollRun $run): array
    {
        return HrPayrollRunLine::query()->where('run_id', $run->id)->where('user_id', $person->id)->sole()->calculationResult();
    }

    private function line(User $person, HrPayrollRun $run): HrPayrollRunLine
    {
        return HrPayrollRunLine::query()->where('run_id', $run->id)->where('user_id', $person->id)->sole();
    }

    /** @param  list<array{code: string, amount: string}>  $lines */
    private function amountOf(array $lines, string $code): ?string
    {
        foreach ($lines as $line) {
            if ($line['code'] === $code) {
                return $line['amount'];
            }
        }

        return null;
    }

    public function test_a_company_gets_the_default_components_and_hr_adds_and_changes_them(): void
    {
        $this->actingAsStaff($this->hr)->get(route('hr.payroll.components', ['company' => $this->company->id]))->assertOk()
            ->assertSee('Basic salary')->assertSee('Employer pension')->assertSee('Worked out here');
        $this->assertSame(12, HrPayComponent::query()->where('company_id', $this->company->id)->count());

        $this->actingAsStaff($this->hr)->post(route('hr.payroll.components.store'), [
            'company_id' => $this->company->id, 'code' => 'phone', 'name' => 'Phone allowance', 'kind' => 'earning', 'method' => 'fixed',
            'recurrence' => 'recurring', 'wps_part' => 'variable', 'is_active' => 1,
        ])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.components.store'), [
            'company_id' => $this->company->id, 'code' => 'PHONE', 'name' => 'Twice', 'kind' => 'earning', 'method' => 'fixed', 'recurrence' => 'recurring', 'wps_part' => 'fixed',
        ])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.components.store'), [
            'company_id' => $this->company->id, 'code' => 'BAD', 'name' => 'Bad', 'kind' => 'earning', 'method' => 'pct_basic', 'rate' => 150, 'recurrence' => 'recurring', 'wps_part' => 'fixed',
        ])->assertSessionHasErrors('rate');
        $this->assertTrue(HrPayComponent::query()->where('code', 'PHONE')->sole()->isPersonal());

        $pension = HrPayComponent::query()->where('company_id', $this->company->id)->where('code', 'EE_PENSION')->sole();
        $this->actingAsStaff($this->hr)->put(route('hr.payroll.components.update', $pension), [
            'name' => 'Employee pension', 'kind' => 'deduction', 'method' => 'pct_basic', 'rate' => 5, 'recurrence' => 'recurring', 'wps_part' => 'fixed', 'is_active' => 1,
        ])->assertSessionHas('hr_status');
        $this->assertSame('5.0000', $pension->refresh()->rate);
        $this->assertTrue($pension->is_active);

        $basic = HrPayComponent::query()->where('company_id', $this->company->id)->where('code', 'BASIC')->sole();
        $this->actingAsStaff($this->hr)->put(route('hr.payroll.components.update', $basic), ['name' => 'Basic pay', 'wps_part' => 'fixed'])->assertSessionHas('hr_status');
        $this->assertTrue($basic->refresh()->is_active);
        $this->assertSame('Basic pay', $basic->name);

        $this->actingAsStaff($this->hr)->put(route('hr.payroll.settings.update', $this->company), ['payroll_engine' => 1, 'wps_employer_id' => '123', 'wps_bank_code' => '600310101'])->assertSessionHas('hr_error');
        $this->assertTrue(AuditLog::query()->where('action', 'hr_pay_component_added')->exists());
    }

    public function test_a_run_is_taken_from_gross_to_net_with_the_pay_structure_proration_and_unpaid_leave(): void
    {
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.components.store'), [
            'company_id' => $this->company->id, 'code' => 'PHONE', 'name' => 'Phone allowance', 'kind' => 'earning', 'method' => 'fixed',
            'recurrence' => 'recurring', 'wps_part' => 'variable', 'is_active' => 1,
        ])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.structures.store', $this->staff), [
            'effective_on' => '2027-01-01', 'currency' => 'AED', 'amounts' => ['PHONE' => '150'], 'reason' => 'Phone for field work',
        ])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.structures.store', $this->staff), [
            'effective_on' => '2027-01-01', 'currency' => 'AED', 'amounts' => ['BASIC' => '9999'], 'reason' => 'Not allowed',
        ])->assertSessionHas('hr_error');
        $this->assertSame(['PHONE' => 150.0], HrPayStructure::query()->sole()->amounts());

        LeaveRequest::factory()->approved()->create(['user_id' => $this->staff->id, 'type' => LeaveType::Unpaid, 'starts_on' => '2027-03-08', 'ends_on' => '2027-03-09', 'days' => 2]);

        $run = $this->openRun();
        $staff = $this->calc($this->staff, $run);
        $joiner = $this->calc($this->joiner, $run);

        $this->assertSame('150.00', $this->amountOf($staff['earnings'], 'PHONE'));
        $this->assertSame('4150.00', $staff['gross']);
        // Unpaid: the fixed monthly earnings 4,150 × 2 ÷ 31 = 267.74.
        $this->assertSame('267.74', $this->amountOf($staff['deductions'], 'UNPAID'));
        $this->assertSame('3882.26', $staff['net']);
        $this->assertSame('3882.26', $this->line($this->staff, $run)->net_pay);
        $this->assertSame('1548.39', $this->amountOf($joiner['earnings'], 'BASIC'));
        $this->assertSame('2064.52', $joiner['gross']);
        $this->assertSame('2064.52', $joiner['net']);

        $this->actingAsStaff($this->hr)->get(route('hr.payroll.runs.show', $run))->assertOk()
            ->assertSee('Gross to net')->assertSee('3,882.26')->assertSee('Phone allowance')->assertSee('Bank files');
        $this->actingAsStaff($this->hr)->get(route('hr.people.file', $this->staff))->assertOk()->assertSee('Pay structure')->assertSee('Phone for field work');
    }

    public function test_a_loan_needs_a_second_person_and_its_instalments_add_up_to_the_loan(): void
    {
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.loans.store'), [
            'user_id' => $this->staff->id, 'kind' => 'loan', 'amount' => '1000', 'instalments' => 3, 'starts_on' => '2027-03', 'reason' => 'Car repair',
        ])->assertSessionHas('hr_status');
        $loan = HrLoan::query()->sole();
        $this->assertSame('AED', $loan->currency);
        $this->assertSame(HrLoan::PROPOSED, $loan->status);
        $this->assertSame('hr_rewards_approval', $this->secondHr->notifications()->sole()->data['kind']);

        $this->actingAsStaff($this->hr)->post(route('hr.payroll.loans.approve', $loan))->assertSessionHas('hr_error');
        $this->actingAsStaff($this->staff)->post(route('hr.payroll.loans.approve', $loan))->assertForbidden();
        $this->assertSame(HrLoan::PROPOSED, $loan->refresh()->status);

        $this->actingAsStaff($this->secondHr)->post(route('hr.payroll.loans.approve', $loan))->assertSessionHas('hr_status');
        $this->assertSame(HrLoan::ACTIVE, $loan->refresh()->status);
        $this->assertSame('hr_loan_decided', $this->staff->notifications()->sole()->data['kind']);

        $taken = [];

        foreach (['2027-03', '2027-04', '2027-05'] as $month) {
            $run = $this->openRun($month);
            $result = $this->calc($this->staff, $run);
            $taken[] = $this->amountOf($result['deductions'], 'LOAN');
            $this->pay($run);
        }

        $this->assertSame(['333.33', '333.33', '333.34'], $taken);
        $this->assertSame('3666.67', $this->calc($this->staff, HrPayrollRun::query()->where('month', 3)->sole())['net']);

        $balance = app(Loans::class)->balance($loan->refresh());
        $this->assertSame(0, $balance['balance']);
        $this->assertSame(100000, $balance['recovered']);
        $this->assertSame(HrLoan::SETTLED, $loan->status);

        $this->actingAsStaff($this->staff)->get(route('hr.people.file', $this->staff))->assertOk()->assertSee('Loans and salary advances')->assertSee('3 of 3');
    }

    public function test_a_loan_settled_early_through_payroll_and_a_leaver_balance_is_flagged(): void
    {
        $loan = HrLoan::factory()->approved()->create(['user_id' => $this->staff->id, 'currency' => 'AED', 'amount' => '1200.00', 'instalments' => 12, 'starts_on' => '2027-03-01', 'prepared_by' => $this->hr->id]);

        $this->pay($this->openRun('2027-03'));
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.loans.settle', $loan), ['how' => 'payroll'])->assertSessionHas('hr_status');

        $april = $this->openRun('2027-04');
        $this->assertSame('1100.00', $this->amountOf($this->calc($this->staff, $april)['deductions'], 'LOAN'));

        $other = HrLoan::factory()->approved()->create(['user_id' => $this->staff->id, 'currency' => 'AED', 'amount' => '600.00', 'instalments' => 6, 'starts_on' => '2027-04-01', 'prepared_by' => $this->hr->id]);
        EmployeeProfile::query()->where('user_id', $this->staff->id)->update(['left_on' => '2027-04-30']);
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.runs.assemble', $april))->assertSessionHas('hr_status');

        $flags = implode(' ', $this->calc($this->staff, $april->refresh())['flags']);
        $this->assertStringContainsString('500.00 is still owed by a leaver', $flags);
        $this->actingAsStaff($this->hr)->get(route('hr.payroll.loans'))->assertOk()->assertSee('Leaver: recover in the final settlement');

        $this->actingAsStaff($this->hr)->post(route('hr.payroll.loans.settle', $other), ['how' => 'cash'])->assertSessionHas('hr_error');
        $this->assertSame(HrLoan::ACTIVE, $other->refresh()->status);
    }

    public function test_a_cash_settlement_is_confirmed_by_a_second_person(): void
    {
        $loan = HrLoan::factory()->approved()->create(['user_id' => $this->staff->id, 'currency' => 'AED', 'amount' => '900.00', 'instalments' => 3, 'starts_on' => '2027-03-01', 'prepared_by' => $this->hr->id]);
        $this->pay($this->openRun('2027-03'));

        $this->actingAsStaff($this->hr)->post(route('hr.payroll.loans.settle', $loan), ['how' => 'cash', 'note' => 'Receipt 42'])->assertSessionHas('hr_status');
        $this->assertSame(HrLoan::SETTLING, $loan->refresh()->status);
        $this->assertSame('600.00', $loan->cash_settled);

        $this->actingAsStaff($this->hr)->post(route('hr.payroll.loans.settle.confirm', $loan))->assertSessionHas('hr_error');
        $this->actingAsStaff($this->secondHr)->post(route('hr.payroll.loans.settle.confirm', $loan))->assertSessionHas('hr_status');
        $this->assertSame(HrLoan::SETTLED, $loan->refresh()->status);
        $this->assertSame(0, app(Loans::class)->balance($loan)['balance']);

        $april = $this->openRun('2027-04');
        $this->assertNull($this->amountOf($this->calc($this->staff, $april)['deductions'], 'LOAN'));
    }

    public function test_a_shortfall_is_carried_to_the_next_run_and_taken_once(): void
    {
        $march = $this->openRun('2027-03');
        $line = $this->line($this->staff, $march);
        $this->actingAsStaff($this->secondHr)->post(route('hr.payroll.one-offs.store', [$march, $line]), ['label' => 'Overpayment recovered', 'amount' => '5000', 'direction' => 'deduction'])->assertSessionHas('hr_status');

        $result = $this->calc($this->staff, $march);
        $this->assertSame('0.00', $result['net']);
        $this->assertSame('1000.00', $result['shortfall']);

        $this->actingAsStaff($this->hr)->post(route('hr.payroll.runs.check', $march))->assertSessionHas('hr_status');
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.runs.sent', $march), ['note' => 'Paid'])->assertSessionHas('hr_status');

        $april = $this->openRun('2027-04');
        $april = $this->calc($this->staff, $april);
        $this->assertSame('1000.00', $this->amountOf($april['deductions'], 'SHORTFALL'));
        $this->assertSame('3000.00', $april['net']);

        $this->actingAsStaff($this->hr)->post(route('hr.payroll.runs.assemble', HrPayrollRun::query()->where('month', 4)->sole()))->assertSessionHas('hr_status');
        $this->assertSame('3000.00', $this->calc($this->staff, HrPayrollRun::query()->where('month', 4)->sole())['net']);

        $may = $this->openRun('2027-05');
        $this->assertNull($this->amountOf($this->calc($this->staff, $may)['deductions'], 'SHORTFALL'));
    }

    public function test_payslips_are_released_when_the_run_is_paid_and_only_to_their_person(): void
    {
        $run = $this->openRun();
        $staffLine = $this->line($this->staff, $run);
        $joinerLine = $this->line($this->joiner, $run);

        $this->actingAsStaff($this->staff)->get(route('hr.payslips.show', $staffLine))->assertForbidden();
        $this->actingAsStaff($this->hr)->get(route('hr.payslips.show', $staffLine))->assertOk()->assertSee('Not released');

        $this->pay($run);
        $this->assertNotNull($run->payslips_released_at);
        $notice = $this->staff->notifications()->sole();
        $this->assertSame('hr_payslip_ready', $notice->data['kind']);
        $this->assertSame('Your payslip for March 2027 is ready', $notice->data['title']);
        $this->assertSame(route('hr.payslips.show', $staffLine), $notice->data['url']);

        $this->actingAsStaff($this->staff)->get(route('hr.payslips.show', $staffLine))->assertOk()
            ->assertSee('Payslip')->assertSee('Westwind Gulf')->assertSee('Basic salary')->assertSee('4,000.00')->assertSee('Year to date, 2027')
            ->assertSee('hr-payslip.css')->assertDontSee('Not released');
        $this->actingAsStaff($this->joiner)->get(route('hr.payslips.show', $staffLine))->assertForbidden();
        $this->actingAsStaff($this->staff)->get(route('hr.payslips.show', $joinerLine))->assertForbidden();
        $this->actingAsStaff($this->staff)->get(route('hr.index'))->assertOk()->assertSee('My payslips')->assertSee(route('hr.payslips.show', $staffLine));

        $april = $this->pay($this->openRun('2027-04'));
        $aprilLine = $this->line($this->staff, $april);
        $this->actingAsStaff($this->staff)->get(route('hr.payslips.show', $aprilLine))->assertOk()->assertSee('8,000.00');
        $this->assertTrue(AuditLog::query()->where('action', 'hr_sensitive_viewed')->where('user_id', $this->hr->id)->where('entity_id', (string) $this->staff->id)->exists());
    }

    public function test_bank_files_of_an_approved_run_list_who_cannot_be_paid(): void
    {
        $this->assertTrue(BankFiles::validIban(self::IBAN));
        $this->assertFalse(BankFiles::validIban('AE070331234567890123457'));

        $run = $this->openRun();
        $this->actingAsStaff($this->hr)->get(route('hr.payroll.runs.wps', $run))->assertRedirect()->assertSessionHas('hr_error');

        $this->actingAsStaff($this->secondHr)->post(route('hr.payroll.runs.check', $run))->assertSessionHas('hr_status');

        $this->actingAsStaff($this->hr)->get(route('hr.payroll.runs.show', $run))->assertOk()
            ->assertSee('Left out of the files')->assertSee('Jana Joiner')->assertSee('No valid IBAN on the staff file.');

        $sif = $this->actingAsStaff($this->hr)->get(route('hr.payroll.runs.wps', $run));
        $sif->assertOk();
        $this->assertStringContainsString('attachment; filename=1234567890123', (string) $sif->headers->get('Content-Disposition'));
        $this->assertStringContainsString('.SIF', (string) $sif->headers->get('Content-Disposition'));
        $lines = explode("\r\n", trim($sif->streamedContent()));
        $this->assertCount(2, $lines);
        $this->assertSame('EDR,12345678901234,803320101,'.self::IBAN.',2027-03-01,2027-03-31,31,4000.00,0.00,0', $lines[0]);
        $this->assertStringStartsWith('SCR,1234567890123,600310101,2027-04-10,', $lines[1]);
        $this->assertStringEndsWith(',032027,1,4000.00,AED,Salary Mar 2027', $lines[1]);

        $advice = $this->actingAsStaff($this->hr)->get(route('hr.payroll.runs.advice', $run));
        $advice->assertOk();
        $this->assertStringContainsString('"Sami Staff",WG-001,'.self::IBAN, $advice->streamedContent());
        $this->assertStringContainsString('4000.00,AED,"Salary Mar 2027"', $advice->streamedContent());
        $this->assertStringNotContainsString('Jana Joiner', $advice->streamedContent());

        $journal = $this->actingAsStaff($this->hr)->get(route('hr.payroll.runs.journal', $run));
        $journal->assertOk();
        $rows = array_map('str_getcsv', array_slice(explode("\n", trim($journal->streamedContent())), 1));
        $debits = array_sum(array_map(fn (array $row): float => (float) $row[7], $rows));
        $credits = array_sum(array_map(fn (array $row): float => (float) $row[8], $rows));
        $this->assertSame(round($debits, 2), round($credits, 2));
        $this->assertSame(6064.52, round($credits, 2));
        $this->assertContains(['Westwind Gulf', '2027-03', 'OPS', 'Operations', '6100', 'Basic salary', 'AED', '3000.00', ''], $rows);
        $this->assertSame(3, AuditLog::query()->where('action', EmployeeMaster::EXPORTED)->where('entity_id', (string) $run->id)->count());
    }

    public function test_an_off_cycle_run_pays_chosen_people_one_off_lines_only(): void
    {
        $regular = $this->openRun();
        $this->actingAsStaff($this->hr)->get(route('hr.payroll.index'))->assertOk()->assertSee('Open an off-cycle run');

        $this->actingAsStaff($this->hr)->post(route('hr.payroll.off-cycle.store'), [
            'company_id' => $this->company->id, 'month' => '2027-03', 'title' => 'Year-end bonus', 'employee_nos' => "WG-001\nWG-404", 'component' => 'BONUS', 'amount' => '500',
        ])->assertSessionHas('hr_error');

        $this->actingAsStaff($this->hr)->post(route('hr.payroll.off-cycle.store'), [
            'company_id' => $this->company->id, 'month' => '2027-03', 'title' => 'Year-end bonus', 'employee_nos' => 'WG-001', 'component' => 'BONUS', 'amount' => '500',
        ])->assertRedirect();

        $off = HrPayrollRun::query()->where('off_cycle_no', 1)->sole();
        $this->assertSame('March 2027, off-cycle 1 (Year-end bonus)', $off->period());
        $this->actingAsStaff($this->hr)->get(route('hr.payroll.index'))->assertOk()->assertSee('Off-cycle');
        $this->assertSame(1, $off->lines()->count());
        $result = $this->calc($this->staff, $off);
        $this->assertSame([['code' => 'BONUS', 'label' => 'Bonus', 'amount' => '500.00', 'wps' => 'variable']], $result['earnings']);
        $this->assertSame('500.00', $result['net']);
        $this->assertSame('hr_payroll_check', $this->secondHr->notifications()->latest()->first()->data['kind']);

        $this->assertSame(2, $regular->lines()->count());
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.runs.assemble', $regular))->assertSessionHas('hr_status');
        $this->assertSame(2, $regular->lines()->count());

        $this->pay($off);
        $this->assertSame('hr_payslip_ready', $this->staff->notifications()->sole()->data['kind']);

        $provider = HrCompany::factory()->create(['name' => 'Provider Co', 'currency' => 'AED']);
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.off-cycle.store'), [
            'company_id' => $provider->id, 'month' => '2027-03', 'title' => 'Bonus', 'employee_nos' => 'WG-001',
        ])->assertSessionHas('hr_error');
    }

    public function test_hr_does_not_put_themselves_in_an_off_cycle_run(): void
    {
        EmployeeProfile::factory()->create(['user_id' => $this->hr->id, 'company_id' => $this->company->id, 'employee_no' => 'WG-099', 'joined_on' => '2025-01-06']);
        $this->openRun();

        $this->actingAsStaff($this->hr)->post(route('hr.payroll.off-cycle.store'), [
            'company_id' => $this->company->id, 'month' => '2027-03', 'title' => 'Year-end bonus', 'employee_nos' => "WG-001\nWG-099", 'component' => 'BONUS', 'amount' => '500',
        ])->assertSessionHas('hr_error', 'Someone else in HR, or an administrator, changes your own payroll line.');
        $this->assertSame(0, HrPayrollRun::query()->where('off_cycle_no', '>', 0)->count());

        $this->actingAsStaff($this->secondHr)->post(route('hr.payroll.off-cycle.store'), [
            'company_id' => $this->company->id, 'month' => '2027-03', 'title' => 'Year-end bonus', 'employee_nos' => "WG-001\nWG-099", 'component' => 'BONUS', 'amount' => '500',
        ])->assertRedirect();
        $this->assertSame(2, HrPayrollRun::query()->where('off_cycle_no', 1)->sole()->lines()->count());
    }

    public function test_a_company_paid_by_a_provider_keeps_the_inputs_only(): void
    {
        $this->company->update(['payroll_engine' => false]);
        $run = $this->openRun();

        $this->assertNull($this->line($this->staff, $run)->calculation);
        $this->actingAsStaff($this->hr)->get(route('hr.payroll.runs.show', $run))->assertOk()->assertDontSee('Gross to net')->assertSee('The provider works out tax');
        $this->pay($run);
        $this->assertNull($run->payslips_released_at);
        $this->assertSame(0, $this->staff->notifications()->count());
        $this->actingAsStaff($this->hr)->get(route('hr.payroll.runs.advice', $run))->assertRedirect()->assertSessionHas('hr_error');
    }

    public function test_bank_details_for_salary_files_are_validated_on_the_staff_file(): void
    {
        $this->actingAsStaff($this->hr)->put(route('hr.people.file.bank', $this->joiner), ['bank_name' => 'SAMPLE Bank', 'iban' => 'AE07 0331 2345 6789 0123 457'])->assertSessionHasErrors('iban');
        $this->actingAsStaff($this->hr)->put(route('hr.people.file.bank', $this->joiner), ['bank_name' => 'SAMPLE Bank', 'iban' => 'ae07 0331 2345 6789 0123 456', 'bank_routing_code' => '12345', 'labour_card_no' => '1'])->assertSessionHasErrors(['bank_routing_code', 'labour_card_no']);
        $this->actingAsStaff($this->hr)->put(route('hr.people.file.bank', $this->joiner), ['bank_name' => 'SAMPLE Bank', 'iban' => 'ae07 0331 2345 6789 0123 456', 'bank_routing_code' => '803320101', 'labour_card_no' => '98765432109876'])->assertSessionHas('hr_status');

        $profile = EmployeeProfile::query()->where('user_id', $this->joiner->id)->sole();
        $this->assertSame(self::IBAN, $profile->iban);
        $this->assertSame('98765432109876', $profile->labour_card_no);
        $this->assertNotSame('98765432109876', DB::table('employee_profiles')->where('user_id', $this->joiner->id)->value('labour_card_no'));
    }
}
