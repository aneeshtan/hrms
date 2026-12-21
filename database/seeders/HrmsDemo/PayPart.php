<?php

namespace Database\Seeders\HrmsDemo;

use App\Hr\Payroll\PayrollRuns;
use App\Hr\Payroll\Provisions;
use App\Hr\Rewards\Benefits;
use App\Hr\Rewards\CompReviews;
use App\Hr\Rewards\MeritMatrix;
use App\Hr\Rewards\SalaryRanges;
use App\Models\EmployeeBenefit;
use App\Models\HrBudget;
use App\Models\HrCompany;
use App\Models\HrExpenseClaim;
use App\Models\HrExpenseLine;
use App\Models\HrPayrollRun;
use App\Models\HrTravelRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Money: three months of payroll sent for four companies and this month's in preparation, the year's budgets, a
 * provisions snapshot, salary ranges, next year's pay review being prepared, the benefits catalogue with who has
 * what, and travel requests and expense claims in every state.
 */
final class PayPart
{
    /** @var list<string> */
    public array $skipped = [];

    public function __construct(private readonly Demo $demo) {}

    public function run(): void
    {
        $this->ranges();
        $this->payroll();
        $this->budgets();
        $this->benefits();
        $this->compReview();
        $this->travel();
        $this->expenses();
    }

    /** Each step runs on its own, so one refusal from a service does not stop the rest of the demo. */
    private function attempt(string $what, callable $step): mixed
    {
        try {
            return $step();
        } catch (Throwable $failure) {
            $this->skipped[] = $what.': '.$failure::class.': '.$failure->getMessage();

            return null;
        }
    }

    /** Approved salary ranges by grade for the UAE trading company, the UK and India, prepared by HR and approved by a second person. */
    private function ranges(): void
    {
        $demo = $this->demo;
        $service = app(SalaryRanges::class);
        $chief = $demo->persona('chief');
        $admin = $demo->persona('admin');

        $this->attempt('Salary ranges', function () use ($service, $chief, $admin, $demo): void {
            $set = $service->createSet(['name' => 'Salary ranges '.$demo->today->year, 'effective_on' => $demo->today->startOfYear()->toDateString()], $chief);

            foreach (['MGT', 'MUK', 'MTI'] as $code) {
                $unit = $demo->codes[$code];

                foreach (array_keys($demo->grades) as $grade) {
                    $pay = OrgPart::payOf($demo, ['unit' => $unit, 'grade' => $grade]);
                    $mid = round(($pay['basic'] + (float) $pay['housing'] + (float) $pay['transport'] + (float) $pay['other']) / 10) * 10;
                    $service->saveRange($set, ['grade_id' => $demo->grades[$grade], 'company_id' => $unit, 'currency' => $pay['currency'], 'min' => round($mid * 0.8), 'mid' => $mid, 'max' => round($mid * 1.2)], $chief);
                }
            }

            $service->approve($set, $admin);
            DB::table('hr_salary_range_sets')->where('id', $set->id)->update(['created_at' => $demo->at($demo->today->startOfYear()->subDays(20)), 'approved_at' => $demo->at($demo->today->startOfYear()->subDays(12))]);
        });
    }

    /**
     * The last three months of payroll for four companies with their branches, opened by group HR, checked by the
     * administrator and sent; the oldest locked. This month's run for the UAE trading company is being prepared.
     */
    private function payroll(): void
    {
        $demo = $this->demo;
        $service = app(PayrollRuns::class);
        $chief = $demo->persona('chief');
        $admin = $demo->persona('admin');

        foreach (['MGT', 'MSA', 'MUK', 'MTI'] as $code) {
            $company = HrCompany::query()->findOrFail($demo->codes[$code]);

            for ($back = 3; $back >= 1; $back--) {
                $month = $demo->today->startOfMonth()->subMonthsNoOverflow($back);
                $this->attempt('Payroll '.$code.' '.$month->format('Y-m'), function () use ($service, $company, $month, $chief, $admin, $back, $demo): void {
                    $run = $service->open($company, $month->year, $month->month, $chief, true);
                    $service->check($run, $admin);
                    $service->markSent($run, 'Uploaded to the payroll provider portal.', $chief);

                    if ($back === 3) {
                        $service->lock($run, $chief);
                    }

                    $sent = $month->endOfMonth()->subDays(5);
                    DB::table('hr_payroll_runs')->where('id', $run->id)->update([
                        'created_at' => $demo->at($sent->subDays(4)), 'updated_at' => $demo->at($sent, 15),
                        'checked_at' => $demo->at($sent->subDays(1), 11), 'sent_at' => $demo->at($sent, 15),
                        'locked_at' => $back === 3 ? $demo->at($sent->addDays(10)) : null,
                    ]);
                });
            }
        }

        $this->attempt('Payroll in preparation', function () use ($service, $demo): void {
            $run = $service->open(HrCompany::query()->findOrFail($demo->codes['MGT']), $demo->today->year, $demo->today->month, $demo->persona('country'), true);
            DB::table('hr_payroll_runs')->where('id', $run->id)->update(['created_at' => $demo->at($demo->today->subDays(1)), 'updated_at' => $demo->at($demo->today->subDays(1))]);
        });

        $last = $demo->today->startOfMonth()->subMonthNoOverflow();
        $this->attempt('Provisions snapshot', fn () => app(Provisions::class)->takeSnapshot(HrCompany::query()->findOrFail($demo->codes['MGT']), $last->year, $last->month, $chief));

        if (HrPayrollRun::query()->count() === 0) {
            $this->skipped[] = 'No payroll run could be opened.';
        }
    }

    /** This year's budget for each company and cost centre: today's headcount plus a little growth, at today's pay. */
    private function budgets(): void
    {
        $demo = $this->demo;
        $counts = [];

        foreach ($demo->active() as $person) {
            $counts[$person['company']][$person['dept']] = ($counts[$person['company']][$person['dept']] ?? 0) + 1;
        }

        $rows = [];

        foreach ($counts as $companyId => $departments) {
            $company = $demo->companies[$companyId];

            foreach ($departments as $department => $headcount) {
                $planned = $headcount + ($demo->chance(0.4) ? $demo->rand(1, max(1, intdiv($headcount, 8))) : 0);
                $pay = OrgPart::payOf($demo, ['unit' => $companyId, 'grade' => 'C']);
                $rows[] = $demo->row(HrBudget::class, [
                    'year' => $demo->today->year, 'company_id' => $companyId, 'cost_centre_id' => $demo->costCentres[$companyId][$department] ?? null,
                    'headcount' => $planned, 'annual_cost' => round($planned * ($pay['basic'] + (float) $pay['housing'] + (float) $pay['transport'] + (float) $pay['other']) * 12 * 1.4, 2),
                    'currency' => $company['currency'], 'updated_by' => $demo->personas['chief'],
                ], $demo->at($demo->today->startOfYear()->subDays(30)));
            }
        }

        $demo->insert('hr_budgets', $rows);
    }

    /** The benefits catalogue by country, saved through the service, and who is enrolled in what. */
    private function benefits(): void
    {
        $demo = $this->demo;
        $service = app(Benefits::class);
        $chief = $demo->persona('chief');
        $catalogue = [
            ['Medical insurance (enhanced)', 'Family cover with the group insurer, including dental.', 'AE', null, null, 'AED', 'yearly', 'C'],
            ['School fees allowance', 'Up to two children, against receipts.', 'AE', 'G', 18000, 'AED', 'yearly', 'L'],
            ['Annual air ticket', 'Return ticket to the home country once a year.', 'AE', null, 2500, 'AED', 'yearly', 'L'],
            ['Car allowance', 'For managers who need a car for work.', 'SA', 'F', 2000, 'SAR', 'monthly', 'F'],
            ['Medical insurance', 'Cover for the employee and family.', 'SA', null, null, 'SAR', 'yearly', 'C'],
            ['Pension (employer 5%)', 'Workplace pension with matched contributions.', 'GB', null, null, 'GBP', 'monthly', 'C'],
            ['Cycle to work scheme', 'Salary sacrifice for a bike and kit.', 'GB', null, 1000, 'GBP', 'one_off', 'L'],
            ['Group health insurance', 'Hospital cover for the employee, spouse and children.', 'IN', null, 500000, 'INR', 'yearly', 'C'],
            ['Meal cards', 'Monthly meal vouchers.', 'IN', null, 2200, 'INR', 'monthly', 'F'],
            ['Wellness allowance', 'Gym, sport or wellbeing spend.', null, null, 300, 'USD', 'per_claim', 'L'],
        ];
        $enrolments = [];

        foreach ($catalogue as [$name, $description, $country, $from, $amount, $currency, $frequency, $kind]) {
            $benefit = $this->attempt('Benefit '.$name, fn () => $service->save(null, [
                'name' => $name, 'description' => $description, 'country' => $country, 'grade_from_id' => $from === null ? null : $demo->grades[$from],
                'amount' => $amount, 'is_limit' => $kind === 'L', 'currency' => $currency, 'frequency' => $frequency, 'is_active' => true,
            ], $chief));

            if ($benefit === null) {
                continue;
            }

            $eligible = array_filter($demo->active(), fn (array $person): bool => ($country === null || $person['country'] === $country) && ($from === null || $person['grade'] >= $from) && $person['type'] !== 'consultant');
            $share = $kind === 'C' ? 0.9 : ($kind === 'F' ? 0.7 : 0.25);

            foreach ($eligible as $person) {
                if (! $demo->chance($share)) {
                    continue;
                }

                $value = $kind === 'C' ? null : ($kind === 'L' ? round($amount * $demo->rand(40, 100) / 100, 2) : (float) $amount);
                $enrolments[] = $demo->row(EmployeeBenefit::class, [
                    'user_id' => $person['id'], 'benefit_id' => $benefit->id, 'amount' => $value === null ? null : number_format($value, 2, '.', ''),
                    'currency' => $currency, 'starts_on' => $person['joined']->max($demo->today->subYears(2)->startOfYear())->toDateString(), 'note' => null,
                    'created_by' => $demo->personas['chief'],
                ], $demo->at($person['joined']->max($demo->today->subYears(2)->startOfYear())));
            }
        }

        $demo->insert('employee_benefits', $enrolments);
    }

    /** Next year's pay review for the UK company, opened by group HR and waiting for managers. */
    private function compReview(): void
    {
        $demo = $this->demo;
        $this->attempt('Pay review', fn () => app(CompReviews::class)->open([
            'company_id' => $demo->codes['MUK'], 'year' => $demo->today->year + 1, 'name' => 'UK pay review '.($demo->today->year + 1),
            'effective_on' => ($demo->today->year + 1).'-04-01', 'basis' => 'gross', 'inflation_pct' => 2.5, 'matrix' => MeritMatrix::DEFAULT,
            'promotion_pct' => 8, 'budget_pct' => 4, 'manager_points' => 2,
        ], $demo->persona('chief')));
    }

    /** About forty trips across the year: done, booked, approved, waiting for the manager or the head, and a few declined. */
    private function travel(): void
    {
        $demo = $this->demo;
        $zones = DB::table('hr_travel_zones')->orderBy('sort_order')->get(['id', 'name', 'countries'])->all();
        $destinations = [
            ['Riyadh', 'SA', 2.0], ['Dubai', 'AE', 2.0], ['London', 'GB', 7.5], ['Bengaluru', 'IN', 4.0], ['Singapore', 'SG', 7.0],
            ['Frankfurt', 'DE', 6.5], ['Cairo', 'EG', 4.0], ['Doha', 'QA', 1.0], ['Muscat', 'OM', 1.0], ['New York', 'US', 14.0], ['Jeddah', 'SA', 2.0],
        ];
        $purposes = ['Customer visits and quarterly business review', 'Supplier audit', 'Regional sales conference', 'Project kick-off with the client', 'Training at the group office', 'Trade show', 'Site inspection'];
        $travellers = array_filter($demo->active(), fn (array $person): bool => in_array($person['dept'], ['Sales', 'Engineering', 'Operations', 'Finance', 'Procurement', 'Marketing'], true) && $person['type'] !== 'labour' && $person['grade'] >= 'C');
        $travellers[$demo->personas['employee']] = $demo->people[$demo->personas['employee']];
        $rows = [];
        $count = $demo->scaled(40, 8);
        $picked = $demo->sample($travellers, $count - 1);
        array_unshift($picked, $demo->people[$demo->personas['employee']]);

        foreach ($picked as $index => $person) {
            [$city, $country, $hours] = $demo->pick(array_values(array_filter($destinations, fn (array $place): bool => $place[1] !== $person['country'])));
            $status = $index === 0 ? HrTravelRequest::WAITING_MANAGER : (string) $demo->weighted([
                HrTravelRequest::COMPLETED => 40, HrTravelRequest::BOOKED => 14, HrTravelRequest::APPROVED => 10, HrTravelRequest::WAITING_MANAGER => 12,
                HrTravelRequest::WAITING_HEAD => 8, HrTravelRequest::DECLINED => 6, HrTravelRequest::CANCELLED => 4, HrTravelRequest::DRAFT => 6,
            ]);
            $past = $status === HrTravelRequest::COMPLETED;
            $start = $past ? $demo->today->subDays($demo->rand(10, 330)) : $demo->today->addDays($demo->rand(6, 60));
            $nights = $demo->rand(2, 6);
            $submitted = $start->subDays($demo->rand(10, 30))->min($demo->today);
            $zone = $this->zoneFor($zones, $country);
            $manager = $person['manager'];
            $head = $this->head($person);
            $managerDone = ! in_array($status, [HrTravelRequest::DRAFT, HrTravelRequest::WAITING_MANAGER], true);
            $headDone = $managerDone && $status !== HrTravelRequest::WAITING_HEAD && $status !== HrTravelRequest::DECLINED;
            $booked = in_array($status, [HrTravelRequest::BOOKED, HrTravelRequest::COMPLETED], true);
            $advance = $demo->chance(0.3) ? number_format($nights * 150 * ($person['country'] === 'IN' ? 80 : 3.67), 2, '.', '') : null;
            $rows[] = $demo->row(HrTravelRequest::class, [
                'user_id' => $person['id'], 'purpose' => $demo->pick($purposes), 'city' => $city, 'country' => $country, 'hr_travel_zone_id' => $zone,
                'is_international' => true, 'starts_on' => $start->toDateString(), 'ends_on' => $start->addDays($nights)->toDateString(),
                'travel_class' => $hours > 6 && $person['grade'] >= 'H' ? 'business' : 'economy', 'flight_hours' => $hours, 'hotel_nights' => $nights,
                'advance_requested' => $advance, 'advance_currency' => $demo->companies[$person['unit']]['currency'],
                'advance_paid' => $advance !== null && $booked ? $advance : null, 'notes' => null,
                'status' => $status, 'is_urgent' => false, 'class_above_entitlement' => false,
                'submitted_at' => $status === HrTravelRequest::DRAFT ? null : $demo->at($submitted),
                'manager_approved_by' => $managerDone ? $manager : null, 'manager_approved_at' => $managerDone ? $demo->at($submitted->addDay()->min($demo->today)) : null,
                'head_approved_by' => $headDone ? $head : null, 'head_approved_at' => $headDone ? $demo->at($submitted->addDays(2)->min($demo->today)) : null,
                'booked_by' => $booked ? ($demo->hrFor[$person['company']] ?? $demo->personas['chief']) : null, 'booked_at' => $booked ? $demo->at($submitted->addDays(3)->min($demo->today)) : null,
                'flight_reference' => $booked ? strtoupper($demo->code(6)) : null, 'hotel_reference' => $booked ? 'HTL-'.$demo->rand(100000, 999999) : null,
                'decided_by' => $status === HrTravelRequest::DECLINED ? $head : null,
                'decision_note' => $status === HrTravelRequest::DECLINED ? 'Please join this one by video; travel budget is closed for the quarter.' : null,
                'completed_at' => $past ? $demo->at($start->addDays($nights + 1)) : null,
            ], $demo->at($submitted->subDay()));
        }

        $demo->insert('hr_travel_requests', $rows);
    }

    /** @param  list<object>  $zones */
    private function zoneFor(array $zones, string $country): ?int
    {
        foreach ($zones as $zone) {
            if (str_contains(strtoupper((string) $zone->countries), $country)) {
                return (int) $zone->id;
            }
        }

        return $zones === [] ? null : (int) end($zones)->id;
    }

    /** @param  array<string, mixed>  $person */
    private function head(array $person): int
    {
        $id = $person['manager'];

        while ($id !== null && ! in_array($this->demo->people[$id]['level'], ['head', 'exec', 'gm', 'country', 'ceo'], true)) {
            $id = $this->demo->people[$id]['manager'];
        }

        return $id ?? $this->demo->personas['chief'];
    }

    /**
     * About sixty expense claims: for completed trips, and for medical, training, phone and fuel outside a trip;
     * approved and paid with salary or directly, waiting for the manager or HR, a few declined and drafts.
     */
    private function expenses(): void
    {
        $demo = $this->demo;
        $trips = DB::table('hr_travel_requests')->where('status', HrTravelRequest::COMPLETED)->get(['id', 'user_id', 'starts_on', 'ends_on', 'hotel_nights'])->all();
        $count = $demo->scaled(60, 10);
        $people = $demo->sample(array_filter($demo->active(), fn (array $person): bool => $person['type'] !== 'labour'), $count);
        $claims = [];

        foreach (array_slice($people, 0, $count) as $index => $person) {
            $trip = $index < count($trips) ? $trips[$index] : null;
            $userId = $trip === null ? $person['id'] : (int) $trip->user_id;
            $owner = $demo->people[$userId];

            if ($index === count($trips)) {
                $owner = $demo->people[$demo->personas['employee']];
                $userId = $owner['id'];
            }

            $currency = $demo->companies[$owner['unit']]['currency'];
            $scale = match ($currency) {
                'INR' => 22.0, 'GBP' => 0.22, 'EUR' => 0.25, 'SGD' => 0.37, 'USD' => 0.27, default => 1.0,
            };
            $status = (string) $demo->weighted([HrExpenseClaim::APPROVED => 55, HrExpenseClaim::WAITING_MANAGER => 15, HrExpenseClaim::WAITING_HR => 15, HrExpenseClaim::DECLINED => 6, HrExpenseClaim::DRAFT => 9]);
            $spent = $trip === null ? $demo->today->subDays($demo->rand(3, 120)) : CarbonImmutable::parse($trip->starts_on);
            $lines = $trip === null
                ? [[$demo->pick(['medical', 'training', 'phone', 'fuel', 'taxi', 'office']), $demo->pick(['Clinic visit', 'Online course fee', 'Mobile bill', 'Fuel for customer visits', 'Taxi to the customer', 'Printer toner']), $demo->rand(80, 900)]]
                : [['flight', 'Return flight', $demo->rand(1500, 4200)], ['hotel', $trip->hotel_nights.' nights', $trip->hotel_nights * $demo->rand(450, 800)], ['meals', 'Meals', $trip->hotel_nights * $demo->rand(120, 220)], ['taxi', 'Airport and local taxis', $demo->rand(120, 400)]];
            $total = 0.0;
            $lineRows = [];

            foreach ($lines as [$category, $description, $amount]) {
                $value = round($amount * $scale, 2);
                $total += $value;
                $lineRows[] = [$category, $description, $value];
            }

            $submitted = $status === HrExpenseClaim::DRAFT ? null : $spent->addDays($demo->rand(2, 12))->min($demo->today);
            $approved = $status === HrExpenseClaim::APPROVED;
            $salary = $demo->chance(0.6);
            $claimId = $demo->insertGetId('hr_expense_claims', $demo->row(HrExpenseClaim::class, [
                'user_id' => $userId, 'hr_travel_request_id' => $trip?->id, 'title' => $trip === null ? ucfirst($lineRows[0][1]) : 'Trip expenses, '.CarbonImmutable::parse($trip->starts_on)->format('M Y'),
                'status' => $status, 'trip_report' => $trip === null ? null : 'Met the customer team; next steps agreed and shared with the account owner.',
                'is_late' => false, 'submitted_at' => $submitted === null ? null : $demo->at($submitted),
                'manager_approved_by' => in_array($status, [HrExpenseClaim::WAITING_HR, HrExpenseClaim::APPROVED], true) ? $owner['manager'] : null,
                'manager_approved_at' => in_array($status, [HrExpenseClaim::WAITING_HR, HrExpenseClaim::APPROVED], true) && $submitted !== null ? $demo->at($submitted->addDay()->min($demo->today)) : null,
                'pay_currency' => $currency, 'rates' => null, 'total' => number_format($total, 2, '.', ''), 'advance_deducted' => '0.00', 'payable' => number_format($total, 2, '.', ''),
                'payment_method' => $approved ? ($salary ? HrExpenseClaim::PAID_WITH_SALARY : HrExpenseClaim::PAID_DIRECTLY) : null,
                'payment_month' => $approved && $salary ? $submitted->addMonthNoOverflow()->startOfMonth()->toDateString() : null,
                'paid_on' => $approved && ! $salary && $submitted->addDays(7)->lessThan($demo->today) ? $submitted->addDays(7)->toDateString() : null,
                'decided_by' => in_array($status, [HrExpenseClaim::APPROVED, HrExpenseClaim::DECLINED], true) ? ($demo->hrFor[$owner['company']] ?? $demo->personas['chief']) : null,
                'decided_at' => in_array($status, [HrExpenseClaim::APPROVED, HrExpenseClaim::DECLINED], true) && $submitted !== null ? $demo->at($submitted->addDays(3)->min($demo->today)) : null,
                'decision_note' => $status === HrExpenseClaim::DECLINED ? 'No receipt attached. Add it and submit again.' : null,
            ], $demo->at($spent)));
            $rows = [];

            foreach ($lineRows as [$category, $description, $value]) {
                $rows[] = $demo->row(HrExpenseLine::class, ['hr_expense_claim_id' => $claimId, 'spent_on' => $spent->toDateString(), 'category' => $category, 'description' => $description, 'amount' => number_format($value, 2, '.', ''), 'currency' => $currency], $demo->at($spent));
            }

            $claims = [...$claims, ...$rows];
        }

        $demo->insert('hr_expense_lines', $claims);
    }
}
