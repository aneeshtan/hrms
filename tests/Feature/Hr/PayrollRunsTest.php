<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\LeaveStatus;
use App\Hr\LeaveType;
use App\Hr\Payroll\PayrollRuns;
use App\Models\AuditLog;
use App\Models\EmployeeMovement;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrBonusLine;
use App\Models\HrBonusRun;
use App\Models\HrCompany;
use App\Models\HrCostCentre;
use App\Models\HrPayrollRun;
use App\Models\HrPayrollRunLine;
use App\Models\HrSeparation;
use App\Models\HrSettlement;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Monthly payroll inputs: proration, pay changes, unpaid leave, bonus, settlements, the check by a second person and the provider file. */
class PayrollRunsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $secondHr;

    private User $thirdHr;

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
        $this->thirdHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hadi HR']);
        $this->staff = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff']);
        $this->joiner = User::factory()->role(Role::Employee)->create(['name' => 'Jana Joiner']);
        $this->leaver = User::factory()->role(Role::Employee)->create(['name' => 'Leo Leaver', 'is_active' => false]);
        $this->company = HrCompany::factory()->create(['name' => 'Westwind Gulf', 'country' => 'AE', 'currency' => 'USD']);
        $this->centre = HrCostCentre::factory()->create(['code' => 'OPS', 'name' => 'Operations', 'gl_code' => '6100', 'company_id' => $this->company->id]);

        EmployeeProfile::factory()->create(['user_id' => $this->staff->id, 'company_id' => $this->company->id, 'cost_centre_id' => $this->centre->id, 'employee_no' => 'WG-001', 'joined_on' => '2025-01-06']);
        EmployeeProfile::factory()->create(['user_id' => $this->joiner->id, 'company_id' => $this->company->id, 'employee_no' => 'WG-002', 'joined_on' => '2027-03-16']);
        EmployeeProfile::factory()->create(['user_id' => $this->leaver->id, 'company_id' => $this->company->id, 'employee_no' => 'WG-003', 'joined_on' => '2024-01-01', 'left_on' => '2027-03-10']);
        EmployeePay::factory()->create(['user_id' => $this->staff->id, 'basic' => '3000.00', 'housing' => '1000.00']);
        EmployeePay::factory()->create(['user_id' => $this->joiner->id, 'effective_on' => '2027-03-16', 'basic' => '3000.00', 'housing' => '1000.00']);
        EmployeePay::factory()->create(['user_id' => $this->leaver->id, 'basic' => '3000.00', 'housing' => '1000.00']);
    }

    private function open(User $actor, string $month = '2027-03'): TestResponse
    {
        return $this->actingAsStaff($actor)->post(route('hr.payroll.runs.store'), ['company_id' => $this->company->id, 'month' => $month]);
    }

    private function payrollRun(string $month = '2027-03'): HrPayrollRun
    {
        [$year, $number] = array_map('intval', explode('-', $month));

        return HrPayrollRun::query()->where('company_id', $this->company->id)->where('year', $year)->where('month', $number)->sole();
    }

    private function line(User $person, ?HrPayrollRun $run = null): HrPayrollRunLine
    {
        return HrPayrollRunLine::query()->where('run_id', ($run ?? $this->payrollRun())->id)->where('user_id', $person->id)->sole();
    }

    public function test_a_mid_month_joiner_and_leaver_are_paid_for_their_calendar_days(): void
    {
        $this->open($this->hr)->assertRedirect();
        $run = $this->payrollRun();

        $this->assertSame(HrPayrollRun::DRAFT, $run->status);
        $this->assertSame($this->hr->id, $run->prepared_by);
        $this->assertSame(3, $run->lines()->count());
        $notice = $this->secondHr->notifications()->sole();
        $this->assertSame('hr_payroll_check', $notice->data['kind']);
        $this->assertSame('Payroll of Westwind Gulf for March 2027 is ready to check', $notice->data['title']);
        $this->assertSame(0, $this->hr->notifications()->count());

        $joiner = $this->line($this->joiner);
        $this->assertSame('16.00', $joiner->days_paid);
        $this->assertSame(31, $joiner->days_in_month);
        $this->assertSame('2064.52', $joiner->gross);
        $this->assertSame('3000.00', $joiner->basic);
        $this->assertStringContainsString('Joined 16 Mar 2027: 16 of 31 calendar days paid. 4,000.00 × 16 ÷ 31 = 2,064.52.', implode(' ', $joiner->workingSteps()));
        $this->assertStringContainsString('Joined 16 Mar', (string) $joiner->note);

        $leaver = $this->line($this->leaver);
        $this->assertSame('10.00', $leaver->days_paid);
        $this->assertSame('1290.32', $leaver->gross);
        $this->assertStringContainsString('Left 10 Mar', (string) $leaver->note);
        $this->assertStringContainsString('No finalised final settlement yet', implode(' ', $leaver->workingSteps()));

        $staff = $this->line($this->staff);
        $this->assertSame('31.00', $staff->days_paid);
        $this->assertSame('4000.00', $staff->gross);
        $this->assertSame($this->centre->id, $staff->cost_centre_id);
        $this->assertNotSame('4000.00', DB::table('hr_payroll_run_lines')->where('id', $staff->id)->value('gross'));

        $this->open($this->secondHr)->assertSessionHas('hr_error');
        $this->assertSame(1, HrPayrollRun::query()->count());
    }

    public function test_a_pay_change_in_the_month_uses_the_pay_at_month_end_and_is_noted(): void
    {
        EmployeeMovement::factory()->create([
            'user_id' => $this->staff->id,
            'kind' => 'pay_change',
            'changes' => [],
            'pay_change' => json_encode(['currency' => 'USD', 'basic' => '3500.00', 'housing' => '1000.00', 'transport' => '0.00', 'other' => '0.00']),
            'status' => EmployeeMovement::APPLIED,
            'effective_on' => '2027-03-15',
            'applied_at' => '2027-03-15 08:00:00',
        ]);
        EmployeePay::factory()->create(['user_id' => $this->staff->id, 'effective_on' => '2027-03-15', 'basic' => '3500.00', 'housing' => '1000.00']);

        $this->open($this->hr)->assertRedirect();
        $line = $this->line($this->staff);

        $this->assertSame('3500.00', $line->basic);
        $this->assertSame('4500.00', $line->gross);
        $this->assertStringContainsStringIgnoringCase('pay changed 15 Mar', (string) $line->note);
        $this->assertStringContainsString('Pay changes from 15 Mar 2027 (Pay change, applied). The pay at month end is used for the whole month.', implode(' ', $line->workingSteps()));
    }

    public function test_unpaid_leave_days_in_the_month_are_counted(): void
    {
        LeaveRequest::factory()->approved()->create(['user_id' => $this->staff->id, 'type' => LeaveType::Unpaid, 'starts_on' => '2027-03-08', 'ends_on' => '2027-03-09', 'days' => 2]);
        LeaveRequest::factory()->approved()->create(['user_id' => $this->staff->id, 'type' => LeaveType::Unpaid, 'starts_on' => '2027-03-30', 'ends_on' => '2027-04-02', 'days' => 4]);
        LeaveRequest::factory()->approved()->create(['user_id' => $this->staff->id, 'type' => LeaveType::Annual, 'starts_on' => '2027-03-22', 'ends_on' => '2027-03-23', 'days' => 2]);
        LeaveRequest::factory()->create(['user_id' => $this->staff->id, 'type' => LeaveType::Unpaid, 'starts_on' => '2027-03-24', 'ends_on' => '2027-03-24', 'days' => 1, 'status' => LeaveStatus::Pending]);

        [$days, $working] = app(PayrollRuns::class)->unpaidLeave($this->staff->load('employeeProfile'), CarbonImmutable::parse('2027-03-01'), CarbonImmutable::parse('2027-03-31'));
        $this->assertSame(4.0, $days);
        $this->assertStringEndsWith('= 4 days.', $working);

        $this->open($this->hr)->assertRedirect();
        $line = $this->line($this->staff);

        $this->assertSame('4.00', $line->unpaid_days);
        $this->assertStringContainsString('4 unpaid days', (string) $line->note);

        if (PayrollRuns::hasAttendance()) {
            $this->assertNotNull($line->overtime_hours);
            $this->assertStringContainsString('4 unpaid leave days', implode(' ', $line->workingSteps()));
        } else {
            $this->assertNull($line->overtime_hours);
            $this->assertStringContainsString('Attendance is not available', implode(' ', $line->workingSteps()));
        }
    }

    public function test_only_a_bonus_of_an_approved_run_paid_in_the_month_is_included(): void
    {
        $bonus = function (string $status, string $payOn, string $amount): void {
            $run = HrBonusRun::query()->create(['year' => 2026, 'basis' => 'basic', 'joined_before' => '2026-10-01', 'pay_on' => $payOn, 'multipliers' => [], 'status' => $status]);
            HrBonusLine::query()->create(['bonus_run_id' => $run->id, 'user_id' => $this->staff->id, 'eligible' => true, 'currency' => 'USD', 'base_amount' => '3000.00', 'amount' => $amount]);
        };
        $bonus(HrBonusRun::APPROVED, '2027-03-20', '6000.00');
        $bonus(HrBonusRun::DRAFT, '2027-03-20', '999.00');
        $bonus(HrBonusRun::APPROVED, '2027-02-28', '777.00');

        $this->open($this->hr)->assertRedirect();
        $line = $this->line($this->staff);

        $this->assertSame('6000.00', $line->bonus);
        $this->assertStringContainsString('Bonus of 2026, approved, paid on 20 Mar 2027: USD 6,000.00.', implode(' ', $line->workingSteps()));
        $this->assertSame('0.00', $this->line($this->joiner)->bonus);
    }

    public function test_a_finalised_final_settlement_of_a_leaver_is_included_and_a_draft_is_not(): void
    {
        $separation = HrSeparation::factory()->accepted('2027-03-10')->create(['user_id' => $this->leaver->id]);
        HrSettlement::factory()->create([
            'hr_separation_id' => $separation->id,
            'user_id' => $this->leaver->id,
            'status' => HrSettlement::FINALISED,
            'left_on' => '2027-03-10',
            'net' => '12345.67',
            'reference' => 'FS-2027-0001',
            'finalised_at' => now(),
        ]);
        $draft = HrSeparation::factory()->accepted('2027-03-31')->create(['user_id' => $this->staff->id]);
        HrSettlement::factory()->create(['hr_separation_id' => $draft->id, 'user_id' => $this->staff->id, 'left_on' => '2027-03-31', 'net' => '500.00']);

        $this->open($this->hr)->assertRedirect();

        $line = $this->line($this->leaver);
        $this->assertSame('12345.67', $line->settlement);
        $this->assertStringContainsString('Final settlement FS-2027-0001, finalised: net USD 12,345.67.', implode(' ', $line->workingSteps()));
        $this->assertSame('0.00', $this->line($this->staff)->settlement);
    }

    public function test_the_checker_is_not_the_preparer_nor_on_a_line_and_a_change_after_the_check_resets_to_draft(): void
    {
        EmployeeProfile::factory()->create(['user_id' => $this->secondHr->id, 'company_id' => $this->company->id, 'joined_on' => '2025-01-06']);
        EmployeePay::factory()->create(['user_id' => $this->secondHr->id]);

        $this->open($this->staff)->assertForbidden();
        $this->open($this->hr)->assertRedirect();
        $run = $this->payrollRun();

        $this->actingAsStaff($this->hr)->post(route('hr.payroll.runs.check', $run))->assertSessionHas('hr_error', 'You prepared or last changed this run. A second person in HR, or an administrator, checks it.');
        $this->actingAsStaff($this->secondHr)->post(route('hr.payroll.runs.check', $run))->assertSessionHas('hr_error', 'Your own pay is in this run, so another person in HR, or an administrator, checks it.');
        $this->actingAsStaff($this->staff)->post(route('hr.payroll.runs.check', $run))->assertForbidden();
        $this->assertSame(HrPayrollRun::DRAFT, $run->refresh()->status);

        $this->actingAsStaff($this->thirdHr)->post(route('hr.payroll.runs.check', $run))->assertSessionHas('hr_status');
        $this->assertSame(HrPayrollRun::CHECKED, $run->refresh()->status);
        $this->assertSame($this->thirdHr->id, $run->checked_by);

        $secondHrLine = $this->line($this->secondHr);
        $this->actingAsStaff($this->secondHr)->post(route('hr.payroll.one-offs.store', [$run, $secondHrLine]), ['label' => 'Phone', 'amount' => 50, 'direction' => 'allowance'])
            ->assertSessionHas('hr_error', 'Someone else in HR, or an administrator, changes your own payroll line.');
        $this->assertSame(HrPayrollRun::CHECKED, $run->refresh()->status);

        $line = $this->line($this->staff);
        $this->actingAsStaff($this->thirdHr)->post(route('hr.payroll.one-offs.store', [$run, $line]), ['label' => 'Phone', 'amount' => 0, 'direction' => 'allowance'])->assertSessionHasErrors('amount');
        $this->actingAsStaff($this->thirdHr)->post(route('hr.payroll.one-offs.store', [$run, $line]), ['label' => 'Phone allowance', 'amount' => 150, 'direction' => 'allowance'])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->thirdHr)->post(route('hr.payroll.one-offs.store', [$run, $line]), ['label' => 'Salary advance', 'amount' => 400, 'direction' => 'deduction'])->assertSessionHas('hr_status');

        $run->refresh();
        $this->assertSame(HrPayrollRun::DRAFT, $run->status);
        $this->assertSame($this->thirdHr->id, $run->prepared_by);
        $this->assertNull($run->checked_by);
        $this->assertSame(-250.0, $line->refresh()->oneOffTotal());
        $this->assertStringContainsString('2 one-off lines', (string) $line->note);

        $this->actingAsStaff($this->thirdHr)->post(route('hr.payroll.runs.check', $run))->assertSessionHas('hr_error');
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.runs.check', $run))->assertSessionHas('hr_status');

        $this->actingAsStaff($this->hr)->post(route('hr.payroll.runs.assemble', $run))->assertSessionHas('hr_status');
        $run->refresh();
        $this->assertSame(HrPayrollRun::DRAFT, $run->status);
        $this->assertSame($this->hr->id, $run->prepared_by);
        $this->assertSame(-250.0, $this->line($this->staff)->oneOffTotal());
    }

    public function test_a_checked_run_is_marked_sent_then_locked_and_no_longer_changes(): void
    {
        $this->open($this->hr)->assertRedirect();
        $run = $this->payrollRun();

        $this->actingAsStaff($this->hr)->post(route('hr.payroll.runs.sent', $run), ['note' => 'Emailed to the provider'])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->secondHr)->post(route('hr.payroll.runs.check', $run))->assertSessionHas('hr_status');
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.runs.lock', $run))->assertSessionHas('hr_error');
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.runs.sent', $run), ['note' => ''])->assertSessionHasErrors('note');
        $this->actingAsStaff($this->hr)->post(route('hr.payroll.runs.sent', $run), ['note' => 'Emailed to the provider'])->assertSessionHas('hr_status');
        $this->assertSame(HrPayrollRun::SENT, $run->refresh()->status);
        $this->assertSame('Emailed to the provider', $run->sent_note);

        $this->actingAsStaff($this->hr)->post(route('hr.payroll.runs.lock', $run))->assertSessionHas('hr_status');
        $this->assertSame(HrPayrollRun::LOCKED, $run->refresh()->status);

        $this->actingAsStaff($this->secondHr)->post(route('hr.payroll.one-offs.store', [$run, $this->line($this->staff)]), ['label' => 'Late claim', 'amount' => 10, 'direction' => 'allowance'])
            ->assertSessionHas('hr_error', 'This run has been sent to the provider, so it no longer changes.');
        $this->actingAsStaff($this->secondHr)->post(route('hr.payroll.runs.assemble', $run))->assertSessionHas('hr_error');
        $this->assertSame(HrPayrollRun::LOCKED, $run->refresh()->status);
    }

    public function test_the_provider_file_has_stable_columns_and_every_download_is_audited(): void
    {
        $this->open($this->hr)->assertRedirect();
        $run = $this->payrollRun();

        $this->assertStringNotContainsString('.csv', route('hr.payroll.runs.export', $run));
        $this->actingAsStaff($this->staff)->get(route('hr.payroll.runs.export', $run))->assertForbidden();

        $csv = $this->actingAsStaff($this->secondHr)->get(route('hr.payroll.runs.export', $run))->assertOk()->streamedContent();
        $rows = array_map(fn (string $row): array => str_getcsv($row, ',', '"', ''), explode("\n", trim(preg_replace('/^\x{FEFF}/u', '', $csv))));

        $this->assertSame(PayrollRuns::COLUMNS, $rows[0]);
        $this->assertSame(['employee_no', 'name', 'company', 'currency', 'basic', 'housing', 'transport', 'other', 'gross', 'days_paid', 'unpaid_days', 'overtime_hours', 'expenses', 'bonus', 'settlement', 'one_offs', 'net_change_note'], $rows[0]);
        $joiner = collect($rows)->first(fn (array $row): bool => $row[1] === 'Jana Joiner');
        $this->assertSame('WG-002', $joiner[0]);
        $this->assertSame('Westwind Gulf', $joiner[2]);
        $this->assertSame('2064.52', $joiner[8]);
        $this->assertSame('16.00', $joiner[9]);

        $entry = AuditLog::query()->where('action', 'hr_sensitive_exported')->where('entity_type', 'hr_payroll_run')->sole();
        $this->assertSame($this->secondHr->id, $entry->user_id);
        $this->assertSame((string) $run->id, (string) $entry->entity_id);
    }

    public function test_the_pages_render_for_hr_and_are_closed_to_staff(): void
    {
        $this->open($this->hr)->assertRedirect();
        $run = $this->payrollRun();

        $this->actingAsStaff($this->hr)->get(route('hr.payroll.index'))->assertOk()
            ->assertSee('Monthly inputs')->assertSee('Westwind Gulf')->assertSee('March 2027')
            ->assertSee('Country payroll calculators (India, Türkiye, Brazil and China) are not part of HRMS.');
        $this->actingAsStaff($this->hr)->get(route('hr.payroll.runs.show', $run))->assertOk()
            ->assertSee('Payroll of Westwind Gulf, March 2027')->assertSee('2,064.52')->assertSee('16 of 31');
        $this->actingAsStaff($this->hr)->get(route('hr.index'))->assertOk()->assertSee(route('hr.payroll.index'));

        foreach ([route('hr.payroll.index'), route('hr.payroll.runs.show', $run), route('hr.payroll.provisions'), route('hr.payroll.finance')] as $url) {
            $this->actingAsStaff($this->staff)->get($url)->assertForbidden();
        }

        $this->actingAsStaff($this->staff)->get(route('hr.index'))->assertOk()->assertDontSee(route('hr.payroll.index'));
    }
}
