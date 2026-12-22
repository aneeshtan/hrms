<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Attendance\OvertimeRates;
use App\Hr\LeaveDesk;
use App\Hr\LeaveRules\LeaveEncashments;
use App\Hr\Payroll\GrossToNet;
use App\Hr\Payroll\PayComponents;
use App\Hr\Payroll\PayrollRuns;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrAttendanceDay;
use App\Models\HrCompany;
use App\Models\HrHoliday;
use App\Models\HrLeaveEncashment;
use App\Models\HrLeaveType;
use App\Models\HrPayComponent;
use App\Models\HrPayrollRun;
use App\Models\HrPayrollRunLine;
use App\Models\LeaveAdjustment;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Overtime paid by rate band (working day, rest day, public holiday) once a company sets its rates, and leave paid out
 * instead of taken: recorded by HR who see pay, approved by someone else, limited by the balance and the yearly cap,
 * and paid once as a one-off of the next monthly run.
 */
class OvertimeRatesAndEncashmentTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $oman;

    private User $payHr;

    private User $secondPayHr;

    private User $hrWithoutPay;

    private User $omanPayHr;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-03-10 06:00:00', 'UTC'));
        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE', 'currency' => 'USD', 'work_pattern' => 'mon_fri']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);
        $this->payHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana Pay']);
        HrAccessGrant::factory()->holder($this->payHr)->country('AE')->seesPay()->create();
        $this->secondPayHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Huda Pay']);
        HrAccessGrant::factory()->holder($this->secondPayHr)->country('AE')->seesPay()->create();
        $this->hrWithoutPay = User::factory()->role(Role::HumanResources)->create(['name' => 'Nadia NoPay']);
        HrAccessGrant::factory()->holder($this->hrWithoutPay)->country('AE')->create();
        $this->omanPayHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Olga Oman']);
        HrAccessGrant::factory()->holder($this->omanPayHr)->country('OM')->seesPay()->create();
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Pat Person', 'email' => 'pat@example.test']);
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'company_id' => $this->gulf->id, 'employee_no' => 'WG-001', 'joined_on' => '2025-01-01', 'employment_type' => 'labour']);
        EmployeePay::factory()->create(['user_id' => $this->person->id, 'basic' => '3000.00', 'housing' => '1000.00']);
    }

    public function test_gross_to_net_pays_each_band_at_its_rate_and_one_rate_without_bands(): void
    {
        $input = ['currency' => 'usd', 'days_in_month' => 31, 'days_paid' => 31, 'components' => $this->components(), 'amounts' => ['BASIC' => '3000.00', 'HOUSING' => '1000.00'], 'overtime_hours' => 10];

        // As today: 10 × 3,000 ÷ 240 × 1.25 = 156.25.
        $this->assertSame([['OVERTIME', 'Overtime (10 hours)', '156.25']], $this->overtimeLines(GrossToNet::calculate($input)));

        // 6 working-day hours at 1.25 = 93.75; 4 rest-day hours at 1.5 = 75.00.
        $banded = GrossToNet::calculate($input + ['overtime_bands' => [
            ['band' => 'weekday', 'label' => 'Working day', 'hours' => 6, 'rate' => 1.25],
            ['band' => 'rest_day', 'label' => 'Rest day', 'hours' => 4, 'rate' => 1.5],
        ]]);
        $this->assertSame([['OVERTIME', 'Overtime, working day (6 hours × 1.25)', '93.75'], ['OVERTIME', 'Overtime, rest day (4 hours × 1.5)', '75.00']], $this->overtimeLines($banded));
        $this->assertSame('4168.75', $banded['gross']);
    }

    public function test_rates_split_approved_hours_by_the_kind_of_day_and_only_hr_of_the_company_sets_them(): void
    {
        $rates = app(OvertimeRates::class);
        $this->assertNull($rates->ratesFor($this->gulf->id));
        $this->assertSame([], $rates->split($this->person->load('employeeProfile'), collect(), 5.0));

        $this->actingAsStaff($this->omanPayHr)->put(route('hr.attendance.overtime-rates', $this->gulf), ['rates' => ['weekday' => '1.25', 'rest_day' => '2', 'holiday' => '2.5']])->assertForbidden();
        $this->actingAsStaff($this->payHr)->put(route('hr.attendance.overtime-rates', $this->gulf), ['rates' => ['weekday' => '9', 'rest_day' => '2', 'holiday' => '2.5']])->assertSessionHasErrors('rates.weekday');
        $this->actingAsStaff($this->payHr)->put(route('hr.attendance.overtime-rates', $this->gulf), ['rates' => ['weekday' => '1.25', 'rest_day' => '2', 'holiday' => '2.5']])->assertSessionHas('hr_status');

        HrHoliday::factory()->create(['country' => 'AE', 'date' => '2027-02-10', 'name' => 'SAMPLE holiday']);
        $days = collect([
            $this->overtimeDay('2027-02-08', 120),
            $this->overtimeDay('2027-02-06', 180),
            $this->overtimeDay('2027-02-10', 60),
        ]);
        $split = app(OvertimeRates::class)->split($this->person->fresh()->load('employeeProfile'), $days, 6.5);

        $this->assertSame([
            ['band' => 'weekday', 'label' => 'Working day', 'hours' => 2.5, 'rate' => 1.25],
            ['band' => 'rest_day', 'label' => 'Rest day', 'hours' => 3.0, 'rate' => 2.0],
            ['band' => 'holiday', 'label' => 'Public holiday', 'hours' => 1.0, 'rate' => 2.5],
        ], $split);
    }

    public function test_a_payroll_run_carries_the_bands_into_the_line_when_rates_are_set(): void
    {
        if (! PayrollRuns::hasAttendance()) {
            $this->markTestSkipped('The Attendance module is not installed.');
        }

        app(OvertimeRates::class)->save($this->gulf, ['weekday' => 1.25, 'rest_day' => 1.5, 'holiday' => 1.5], $this->payHr);
        $this->overtimeDay('2027-02-06', 240);
        $this->overtimeDay('2027-02-08', 120);

        $this->actingAsStaff($this->payHr)->post(route('hr.payroll.runs.store'), ['company_id' => $this->gulf->id, 'month' => '2027-02'])->assertRedirect();
        $line = $this->runLine('2027-02');

        $this->assertSame('6.00', $line->overtime_hours);
        $this->assertSame([['band' => 'weekday', 'label' => 'Working day', 'hours' => 2, 'rate' => 1.25], ['band' => 'rest_day', 'label' => 'Rest day', 'hours' => 4, 'rate' => 1.5]], $line->overtimeBands());
        $this->assertStringContainsString('Overtime by rate: working day 2 hours × 1.25, rest day 4 hours × 1.5.', implode(' ', $line->workingSteps()));
    }

    public function test_leave_paid_out_is_recorded_approved_by_someone_else_and_taken_off_the_balance(): void
    {
        Notification::fake();
        $this->encashableAnnual(cap: 5);

        // HR without pay, HR of another company and the person themself cannot record it.
        $this->record($this->hrWithoutPay, 2)->assertSessionHas('hr_error');
        $this->record($this->omanPayHr, 2)->assertSessionHas('hr_error');
        $this->assertSame(0, HrLeaveEncashment::query()->count());

        // The yearly cap, half days and the kind of leave are checked.
        $this->record($this->payHr, 6)->assertSessionHas('hr_error');
        $this->record($this->payHr, 1.3)->assertSessionHas('hr_error');
        $this->record($this->payHr, 1, 'sick')->assertSessionHas('hr_error');

        $this->record($this->payHr, 3)->assertSessionHas('hr_status');
        $encashment = HrLeaveEncashment::query()->sole();
        $this->assertSame(['100.00', '300.00', 'USD', 30], [$encashment->daily_rate, $encashment->amount, $encashment->currency, $encashment->divisor]);
        $this->assertNotSame('300.00', \DB::table('hr_leave_encashments')->where('id', $encashment->id)->value('amount'), 'The amount is kept sealed.');

        // The recorder cannot approve their own; HR without pay cannot either.
        $this->actingAsStaff($this->payHr)->put(route('hr.leave-encashments.decide', $encashment), ['decision' => 'approve'])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->hrWithoutPay)->put(route('hr.leave-encashments.decide', $encashment), ['decision' => 'approve'])->assertForbidden();
        $this->assertSame(HrLeaveEncashment::PENDING, $encashment->fresh()->status);

        $before = app(LeaveDesk::class)->balance($this->person->fresh(), 2027)['annual']['available'];
        $this->actingAsStaff($this->secondPayHr)->put(route('hr.leave-encashments.decide', $encashment), ['decision' => 'approve'])->assertSessionHas('hr_status');
        $after = app(LeaveDesk::class)->balance($this->person->fresh(), 2027)['annual']['available'];

        $this->assertSame(HrLeaveEncashment::APPROVED, $encashment->fresh()->status);
        $this->assertEqualsWithDelta($before - 3, $after, 0.001);
        $this->assertSame(LeaveAdjustment::KIND_ENCASHMENT, LeaveAdjustment::query()->sole()->kind);
        Notification::assertSentTo($this->person, HrNotice::class, fn (HrNotice $notice): bool => $notice->kind === HrNotice::ENCASHMENT_DECIDED);

        // Only two more days fit under the cap of five a year.
        $this->record($this->payHr, 3)->assertSessionHas('hr_error');
        $this->record($this->payHr, 2)->assertSessionHas('hr_status');

        // The list with amounts is shown to HR who see pay, and not to HR without pay.
        $this->actingAsStaff($this->secondPayHr)->get(route('hr.leave-rules.index'))->assertOk()->assertSee('Leave paid out')->assertSee('USD 300.00');
        $this->actingAsStaff($this->hrWithoutPay)->get(route('hr.leave-rules.index'))->assertOk()->assertDontSee('USD 300.00');
    }

    public function test_nobody_in_hr_approves_leave_paid_out_to_themselves(): void
    {
        $this->encashableAnnual(cap: null);
        EmployeeProfile::factory()->create(['user_id' => $this->secondPayHr->id, 'company_id' => $this->gulf->id, 'employee_no' => 'WG-002', 'joined_on' => '2025-01-01', 'employment_type' => 'labour']);
        EmployeePay::factory()->create(['user_id' => $this->secondPayHr->id, 'basic' => '3000.00', 'housing' => '1000.00']);
        $encashment = app(LeaveEncashments::class)->record($this->secondPayHr->fresh(), 'annual', 2, 2027, null, $this->payHr);

        $this->actingAsStaff($this->secondPayHr)->put(route('hr.leave-encashments.decide', $encashment), ['decision' => 'approve'])
            ->assertSessionHas('hr_error', 'This is about you, so someone else in HR, or an administrator, approves this leave encashment.');
        $this->assertSame(HrLeaveEncashment::PENDING, $encashment->fresh()->status);
        $this->assertSame(0, LeaveAdjustment::query()->count());
    }

    public function test_approved_leave_paid_out_is_a_one_off_of_the_next_monthly_run_once(): void
    {
        $this->encashableAnnual(cap: null);
        app(LeaveEncashments::class)->saveDivisor($this->gulf, 26, $this->payHr);
        $this->actingAsStaff($this->payHr);
        $encashment = app(LeaveEncashments::class)->record($this->person->fresh(), 'annual', 2.5, 2027, null, $this->payHr);
        $this->assertSame(['115.38', '288.45', 26], [$encashment->daily_rate, $encashment->amount, $encashment->divisor]);
        app(LeaveEncashments::class)->decide($encashment, $this->secondPayHr, true);

        $this->actingAsStaff($this->payHr)->post(route('hr.payroll.runs.store'), ['company_id' => $this->gulf->id, 'month' => '2027-03'])->assertRedirect();
        $line = $this->runLine('2027-03');
        $oneOffs = collect($line->oneOffItems());
        $this->assertTrue($oneOffs->contains(fn (array $item): bool => $item['label'] === 'Leave paid out: 2.5 days at 115.38 a day' && (float) $item['amount'] === 288.45));

        // The April run does not pay it again.
        $this->travelTo(CarbonImmutable::parse('2027-04-10 06:00:00', 'UTC'));
        $this->actingAsStaff($this->payHr)->post(route('hr.payroll.runs.store'), ['company_id' => $this->gulf->id, 'month' => '2027-04'])->assertRedirect();
        $this->assertFalse(collect($this->runLine('2027-04')->oneOffItems())->contains(fn (array $item): bool => str_starts_with($item['label'], 'Leave paid out')));
    }

    private function encashableAnnual(?float $cap): void
    {
        HrLeaveType::factory()->create(['key' => 'annual', 'label' => 'Annual leave', 'allowance_days' => 25, 'needs_balance' => true, 'encashable' => true, 'encash_max_days' => $cap]);
    }

    private function record(User $actor, float $days, string $type = 'annual'): TestResponse
    {
        return $this->actingAsStaff($actor)->post(route('hr.leave-encashments.store'), ['person' => 'WG-001', 'leave_type' => $type, 'days' => $days, 'year' => 2027]);
    }

    private function overtimeDay(string $date, int $minutes): HrAttendanceDay
    {
        return HrAttendanceDay::factory()->create([
            'user_id' => $this->person->id, 'work_date' => $date, 'first_in' => '09:00:00', 'last_out' => '18:00:00',
            'overtime_minutes' => $minutes, 'overtime_approved_minutes' => $minutes, 'overtime_decided_at' => now(),
        ]);
    }

    private function runLine(string $month): HrPayrollRunLine
    {
        [$year, $number] = array_map('intval', explode('-', $month));
        $run = HrPayrollRun::query()->where('company_id', $this->gulf->id)->where('year', $year)->where('month', $number)->sole();

        return HrPayrollRunLine::query()->where('run_id', $run->id)->where('user_id', $this->person->id)->sole();
    }

    /** @return list<HrPayComponent> */
    private function components(): array
    {
        $components = [];

        foreach (PayComponents::DEFAULTS as [$code, $name, $kind, $method, $rate, $recurrence, $wps, $system, $order, $active]) {
            $components[] = new HrPayComponent([
                'code' => $code, 'name' => $name, 'kind' => $kind, 'method' => $method, 'rate' => $rate, 'recurrence' => $recurrence,
                'wps_part' => $wps, 'system_key' => $system, 'sort_order' => $order, 'is_active' => $active,
            ]);
        }

        return $components;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function overtimeLines(array $result): array
    {
        return array_values(array_map(fn (array $line): array => [$line['code'], $line['label'], $line['amount']], array_filter($result['earnings'], fn (array $line): bool => $line['code'] === 'OVERTIME')));
    }
}
