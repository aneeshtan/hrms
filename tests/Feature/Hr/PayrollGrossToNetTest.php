<?php

namespace Tests\Feature\Hr;

use App\Hr\Payroll\GrossToNet;
use App\Hr\Payroll\PayComponents;
use App\Models\HrPayComponent;
use Tests\TestCase;

/** Worked examples of gross to net: proration, percentages, unpaid leave, overtime, loans that do not fit and the shortfall carried. */
class PayrollGrossToNetTest extends TestCase
{
    /**
     * The default components of a company, with the employee pension at 5% of basic and the employer pension at
     * 12.5% of basic switched on, and a phone allowance and a fixed accommodation deduction kept on each person.
     *
     * @return list<HrPayComponent>
     */
    private function components(): array
    {
        $components = [];

        foreach (PayComponents::DEFAULTS as [$code, $name, $kind, $method, $rate, $recurrence, $wps, $system, $order, $active]) {
            $components[] = new HrPayComponent([
                'code' => $code, 'name' => $name, 'kind' => $kind, 'method' => $method, 'rate' => $rate, 'recurrence' => $recurrence,
                'wps_part' => $wps, 'system_key' => $system, 'sort_order' => $order, 'is_active' => $active,
            ]);
        }

        foreach ($components as $component) {
            if ($component->code === 'EE_PENSION') {
                $component->rate = '5.0000';
                $component->is_active = true;
            }

            if ($component->code === 'ER_PENSION') {
                $component->rate = '12.5000';
                $component->is_active = true;
            }
        }

        $components[] = new HrPayComponent(['code' => 'PHONE', 'name' => 'Phone allowance', 'kind' => HrPayComponent::EARNING, 'method' => HrPayComponent::FIXED, 'recurrence' => HrPayComponent::RECURRING, 'wps_part' => HrPayComponent::WPS_VARIABLE, 'is_active' => true]);
        $components[] = new HrPayComponent(['code' => 'ROOM', 'name' => 'Accommodation', 'kind' => HrPayComponent::DEDUCTION, 'method' => HrPayComponent::FIXED, 'recurrence' => HrPayComponent::RECURRING, 'wps_part' => HrPayComponent::WPS_FIXED, 'is_active' => true]);

        return $components;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function calculate(array $overrides = []): array
    {
        return GrossToNet::calculate($overrides + [
            'currency' => 'aed',
            'days_in_month' => 31,
            'days_paid' => 31,
            'components' => $this->components(),
            'amounts' => ['BASIC' => '3000.00', 'HOUSING' => '1000.00'],
        ]);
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

    public function test_a_whole_month_with_percentages_of_basic(): void
    {
        $result = $this->calculate();

        $this->assertSame('AED', $result['currency']);
        $this->assertSame('3000.00', $this->amountOf($result['earnings'], 'BASIC'));
        $this->assertSame('1000.00', $this->amountOf($result['earnings'], 'HOUSING'));
        $this->assertSame('4000.00', $result['gross']);
        $this->assertSame('150.00', $this->amountOf($result['deductions'], 'EE_PENSION'));
        $this->assertSame('375.00', $this->amountOf($result['employer'], 'ER_PENSION'));
        $this->assertSame('150.00', $result['total_deductions']);
        $this->assertSame('3850.00', $result['net']);
        $this->assertSame('375.00', $result['employer_cost']);
        $this->assertSame('3850.00', $result['wps_fixed']);
        $this->assertSame('0.00', $result['wps_variable']);
        $this->assertSame([], $result['flags']);
    }

    public function test_a_joiner_on_the_16th_is_paid_16_of_31_days_component_by_component(): void
    {
        $result = $this->calculate(['days_paid' => 16, 'amounts' => ['BASIC' => '3000.00', 'HOUSING' => '1000.00', 'PHONE' => '100.00', 'ROOM' => '250.00']]);

        // 3,000 × 16 ÷ 31 = 1,548.387 → 1,548.39; 1,000 × 16 ÷ 31 = 516.129 → 516.13; 100 × 16 ÷ 31 = 51.613 → 51.61.
        $this->assertSame('1548.39', $this->amountOf($result['earnings'], 'BASIC'));
        $this->assertSame('516.13', $this->amountOf($result['earnings'], 'HOUSING'));
        $this->assertSame('51.61', $this->amountOf($result['earnings'], 'PHONE'));
        $this->assertSame('2116.13', $result['gross']);
        // 250 × 16 ÷ 31 = 129.032 → 129.03; pension 5% of the prorated basic 1,548.39 = 77.4195 → 77.42.
        $this->assertSame('129.03', $this->amountOf($result['deductions'], 'ROOM'));
        $this->assertSame('77.42', $this->amountOf($result['deductions'], 'EE_PENSION'));
        $this->assertSame('193.55', $this->amountOf($result['employer'], 'ER_PENSION'));
        $this->assertSame('1909.68', $result['net']);
        // Fixed income is capped at net pay; the phone allowance is variable.
        $this->assertSame('1909.68', $result['wps_fixed']);
        $this->assertSame('0.00', $result['wps_variable']);
    }

    public function test_percentage_of_gross_and_a_component_switched_off_for_the_person(): void
    {
        $components = $this->components();
        $components[] = new HrPayComponent(['code' => 'SI', 'name' => 'Social insurance', 'kind' => HrPayComponent::DEDUCTION, 'method' => HrPayComponent::PERCENT_OF_GROSS, 'rate' => '7.0000', 'recurrence' => HrPayComponent::RECURRING, 'wps_part' => HrPayComponent::WPS_FIXED, 'is_active' => true]);

        $result = $this->calculate(['components' => $components, 'off' => ['EE_PENSION', 'ER_PENSION'], 'amounts' => ['BASIC' => '2500.00', 'HOUSING' => '833.33', 'PHONE' => '0']]);

        // 7% of 3,333.33 = 233.3331 → 233.33.
        $this->assertSame('233.33', $this->amountOf($result['deductions'], 'SI'));
        $this->assertNull($this->amountOf($result['deductions'], 'EE_PENSION'));
        $this->assertSame([], $result['employer']);
        $this->assertSame('3100.00', $result['net']);
    }

    public function test_unpaid_leave_overtime_expenses_bonus_and_one_offs(): void
    {
        $result = $this->calculate([
            'off' => ['EE_PENSION', 'ER_PENSION'],
            'unpaid_days' => 2,
            'overtime_hours' => 10,
            'expenses' => 120.5,
            'bonus' => 500,
            'one_offs' => [['label' => 'Arrears for February', 'amount' => 200, 'component' => 'ARREARS'], ['label' => 'Damaged laptop', 'amount' => -75.25]],
        ]);

        // Unpaid: 4,000 × 2 ÷ 31 = 258.064 → 258.06. Overtime: 10 × 3,000 ÷ 240 × 1.25 = 156.25.
        $this->assertSame('258.06', $this->amountOf($result['deductions'], 'UNPAID'));
        $this->assertSame('156.25', $this->amountOf($result['earnings'], 'OVERTIME'));
        $this->assertSame('120.50', $this->amountOf($result['earnings'], 'EXPENSES'));
        $this->assertSame('500.00', $this->amountOf($result['earnings'], 'BONUS_RUN'));
        $this->assertSame('200.00', $this->amountOf($result['earnings'], 'ARREARS'));
        $this->assertSame('75.25', $this->amountOf($result['deductions'], 'ONE_OFF'));
        $this->assertSame('4976.75', $result['gross']);
        $this->assertSame('333.31', $result['total_deductions']);
        $this->assertSame('4643.44', $result['net']);
        $this->assertSame('4000.00', $result['wps_fixed']);
        $this->assertSame('643.44', $result['wps_variable']);
    }

    public function test_a_loan_instalment_that_does_not_fit_is_cut_and_the_rest_is_a_shortfall(): void
    {
        $result = $this->calculate([
            'off' => ['EE_PENSION', 'ER_PENSION'],
            'days_paid' => 10,
            'amounts' => ['BASIC' => '3100.00'],
            'one_offs' => [['label' => 'Recovery of an overpayment', 'amount' => -900]],
            'loans' => [['id' => 7, 'label' => 'Loan repayment 1 of 3', 'due' => '333.33']],
        ]);

        // 3,100 × 10 ÷ 31 = 1,000.00, less 900 leaves 100: only 100 of the instalment fits.
        $this->assertSame('1000.00', $result['gross']);
        $this->assertSame('100.00', $result['loans'][7]);
        $this->assertSame('0.00', $result['net']);
        $this->assertSame('0.00', $result['shortfall']);
        $this->assertStringContainsString('only 100.00 of the instalment of 333.33 fits', $result['flags'][0]);

        $short = $this->calculate([
            'off' => ['EE_PENSION', 'ER_PENSION'],
            'days_paid' => 10,
            'amounts' => ['BASIC' => '3100.00'],
            'one_offs' => [['label' => 'Recovery of an overpayment', 'amount' => -1250.40]],
            'loans' => [['id' => 7, 'label' => 'Loan repayment 1 of 3', 'due' => '333.33']],
        ]);

        $this->assertSame('0.00', $short['loans'][7]);
        $this->assertSame('0.00', $short['net']);
        $this->assertSame('250.40', $short['shortfall']);
        $this->assertSame('0.00', $short['wps_fixed']);
        $this->assertCount(2, $short['flags']);

        $next = $this->calculate(['off' => ['EE_PENSION', 'ER_PENSION'], 'shortfall_in' => 250.40]);
        $this->assertSame('250.40', $this->amountOf($next['deductions'], 'SHORTFALL'));
        $this->assertSame('3749.60', $next['net']);
    }

    public function test_money_is_counted_in_cents(): void
    {
        $this->assertSame(154839, GrossToNet::share(300000, 16, 31));
        $this->assertSame('1548.39', GrossToNet::money(154839));
        $this->assertSame('-0.05', GrossToNet::money(-5));
        $this->assertSame(1001, GrossToNet::cents('10.005'));
        $this->assertSame(10, GrossToNet::cents(0.1));
    }
}
