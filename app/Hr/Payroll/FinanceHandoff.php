<?php

namespace App\Hr\Payroll;

use App\Audit\AuditLogger;
use App\Hr\Access\Scope;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Reports\EmployeeMaster;
use App\Hr\Rewards\CsvSheet;
use App\Models\HrBudget;
use App\Models\HrCompany;
use App\Models\HrCostCentre;
use App\Models\HrPayrollRun;
use App\Models\HrPayrollRunLine;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The hand-off to Finance: a month's staff cost of a company by cost centre and its general ledger code (gross pay,
 * movement in provisions, bonus, expenses, final settlements, one-offs and headcount), taken from that month's payroll
 * run and provision snapshots; and a yearly headcount and cost budget per company or cost centre, set against what the
 * runs of the year so far show. The actual cost against a budget is gross pay, bonus and one-off lines.
 *
 * @phpstan-type CostRow array{cost_centre: HrCostCentre|null, currency: string, headcount: int, gross: float, provisions: float|null, bonus: float, expenses: float, settlement: float, one_offs: float, total: float}
 */
final class FinanceHandoff
{
    public const COLUMNS = [
        'company', 'month', 'cost_centre_code', 'cost_centre_name', 'gl_code', 'currency', 'headcount', 'gross_pay',
        'provisions_movement', 'bonus', 'expenses', 'final_settlements', 'one_offs', 'total',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Provisions $provisions,
        private readonly PayAccess $payAccess,
    ) {}

    public function run(HrCompany $company, int $year, int $month): ?HrPayrollRun
    {
        return HrPayrollRun::query()->where('company_id', $company->id)->where('year', $year)->where('month', $month)->where('off_cycle_no', 0)->first();
    }

    /**
     * Whether the month's provisions can be handed to Finance, and what to tell HR when not.
     *
     * @return array{ready: bool, opening: bool, message: string|null}
     */
    public function provisionsStatus(HrCompany $company, int $year, int $month): array
    {
        return $this->provisions->handoffStatus($company, $year, $month);
    }

    /**
     * The month's cost by cost centre and currency. Empty when the month has no payroll run. Provisions are null,
     * and left out of the total, until the snapshots the movement needs are kept.
     *
     * @return list<CostRow>
     */
    public function summary(HrCompany $company, int $year, int $month): array
    {
        $run = $this->run($company, $year, $month);

        if ($run === null) {
            return [];
        }

        $rows = [];

        foreach ($run->lines()->get() as $line) {
            $key = $line->cost_centre_id.'|'.$line->currency;
            $row = $rows[$key] ?? $this->blank($line->cost_centre_id, $line->currency);
            $row['headcount'] += (float) $line->days_paid > 0 ? 1 : 0;
            $row['gross'] += $line->amount('gross');
            $row['bonus'] += $line->amount('bonus');
            $row['expenses'] += $line->amount('expenses');
            $row['settlement'] += $line->amount('settlement');
            $row['one_offs'] += $line->oneOffTotal();
            $rows[$key] = $row;
        }

        foreach ($this->provisions->movementByCostCentre($company, $year, $month) as $key => $movement) {
            [$costCentreId, $currency] = explode('|', $key);
            $rows[$key] ??= $this->blank($costCentreId === '' ? null : (int) $costCentreId, $currency);
            $rows[$key]['provisions'] += $movement;
        }

        $provisionsReady = $this->provisions->handoffStatus($company, $year, $month)['ready'];
        $centres = HrCostCentre::query()->whereIn('id', array_filter(array_column($rows, 'cost_centre_id')))->get()->keyBy('id');

        $result = array_map(function (array $row) use ($centres, $provisionsReady): array {
            foreach (['gross', 'provisions', 'bonus', 'expenses', 'settlement', 'one_offs'] as $field) {
                $row[$field] = round($row[$field], 2);
            }

            $row['total'] = round($row['gross'] + $row['provisions'] + $row['bonus'] + $row['expenses'] + $row['settlement'] + $row['one_offs'], 2);
            $row['provisions'] = $provisionsReady ? $row['provisions'] : null;
            $row['cost_centre'] = $row['cost_centre_id'] === null ? null : $centres->get($row['cost_centre_id']);
            unset($row['cost_centre_id']);

            return $row;
        }, array_values($rows));

        usort($result, fn (array $a, array $b): int => [(string) $a['cost_centre']?->code, $a['currency']] <=> [(string) $b['cost_centre']?->code, $b['currency']]);

        return $result;
    }

    /** The month's cost by cost centre as a CSV file for Finance. Every download is recorded in the audit log. */
    public function csv(HrCompany $company, int $year, int $month, User $actor): string
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizeCompany($actor, $company);

        $rows = $this->summary($company, $year, $month);

        if ($rows === []) {
            throw new LeaveDenied('Open the payroll of '.$company->name.' for '.CarbonImmutable::create($year, $month, 1)->format('F Y').' first: the cost comes from its run.');
        }

        $this->audit->record(EmployeeMaster::EXPORTED, $actor, 'hr_company', $company->id, null, null, [
            'scope' => 'finance cost summary',
            'period' => sprintf('%04d-%02d', $year, $month),
            'rows' => count($rows),
            'format' => 'csv',
            'shown' => ['pay'],
        ]);

        $period = sprintf('%04d-%02d', $year, $month);
        $money = fn (float $amount): string => number_format($amount, 2, '.', '');

        return CsvSheet::write(self::COLUMNS, array_map(fn (array $row): array => [
            $company->name, $period, $row['cost_centre']?->code ?? '', $row['cost_centre']?->name ?? 'No cost centre', $row['cost_centre']?->gl_code ?? '',
            $row['currency'], $row['headcount'], $money($row['gross']), $row['provisions'] === null ? '' : $money($row['provisions']), $money($row['bonus']), $money($row['expenses']),
            $money($row['settlement']), $money($row['one_offs']), $money($row['total']),
        ], $rows));
    }

    /**
     * Sets the budget of a company, or one of its cost centres, for a year.
     *
     * @param  array{year: int|string, company_id: int|string, cost_centre_id?: int|string|null, headcount: int|string, annual_cost: int|float|string, currency?: string|null}  $input
     */
    public function saveBudget(array $input, User $actor): HrBudget
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizeCompany($actor, (int) $input['company_id']);

        $costCentreId = empty($input['cost_centre_id']) ? null : (int) $input['cost_centre_id'];
        $company = HrCompany::query()->findOrFail((int) $input['company_id']);

        if ($costCentreId !== null) {
            $centre = HrCostCentre::query()->findOrFail($costCentreId);

            if ($centre->company_id !== null && $centre->company_id !== $company->id) {
                throw new LeaveDenied('Cost centre '.$centre->code.' belongs to another company.');
            }
        }

        $budget = HrBudget::query()
            ->where('year', (int) $input['year'])
            ->where('company_id', $company->id)
            ->when($costCentreId === null, fn ($query) => $query->whereNull('cost_centre_id'), fn ($query) => $query->where('cost_centre_id', $costCentreId))
            ->first() ?? new HrBudget(['year' => (int) $input['year'], 'company_id' => $company->id, 'cost_centre_id' => $costCentreId]);

        $budget->fill([
            'headcount' => (int) $input['headcount'],
            'annual_cost' => number_format((float) $input['annual_cost'], 2, '.', ''),
            'currency' => strtoupper((string) (($input['currency'] ?? null) ?: $company->currency ?: 'USD')),
            'updated_by' => $actor->id,
        ])->save();

        $this->audit->record('hr_budget_saved', $actor, 'hr_budget', $budget->id, null, [
            'year' => $budget->year, 'company_id' => $budget->company_id, 'cost_centre_id' => $budget->cost_centre_id,
            'headcount' => $budget->headcount, 'annual_cost' => $budget->annual_cost, 'currency' => $budget->currency,
        ]);

        return $budget;
    }

    public function removeBudget(HrBudget $budget, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizeCompany($actor, $budget->company_id);

        $this->audit->record('hr_budget_removed', $actor, 'hr_budget', $budget->id, ['year' => $budget->year, 'company_id' => $budget->company_id, 'cost_centre_id' => $budget->cost_centre_id]);
        $budget->delete();
    }

    /**
     * Each budget of the year against the payroll runs so far: the budget to date is the annual cost over the months
     * up to the latest run; actual headcount is that run's; actual cost is gross pay, bonus and one-offs in the
     * budget's currency.
     *
     * @param  Scope|null  $scope  Only the budgets of the companies in it (the person's pay scope); every budget when null.
     * @return list<array{budget: HrBudget, months: int, budget_to_date: float, actual_cost: float, actual_headcount: int, difference: float}>
     */
    public function budgetVsActual(int $year, ?int $companyId = null, ?Scope $scope = null): array
    {
        $budgets = ($scope ?? Scope::everyone())->constrainByCompany(HrBudget::query())
            ->where('year', $year)
            ->when($companyId !== null, fn ($query) => $query->where('company_id', $companyId))
            ->with(['company:id,name', 'costCentre:id,code,name'])
            ->get();

        if ($budgets->isEmpty()) {
            return [];
        }

        $runs = HrPayrollRun::query()->where('year', $year)->whereIn('company_id', $budgets->pluck('company_id')->unique())->with('lines')->get()->groupBy('company_id');
        $result = [];

        foreach ($budgets as $budget) {
            /** @var Collection<int, HrPayrollRun> $companyRuns */
            $companyRuns = $runs->get($budget->company_id, collect());
            $latest = $companyRuns->sortByDesc('month')->first();
            $months = (int) ($latest?->month ?? 0);
            $matches = fn (HrPayrollRunLine $line): bool => $line->currency === $budget->currency
                && ($budget->cost_centre_id === null || $line->cost_centre_id === $budget->cost_centre_id);

            $actual = 0.0;

            foreach ($companyRuns as $run) {
                foreach ($run->lines->filter($matches) as $line) {
                    $actual += $line->amount('gross') + $line->amount('bonus') + $line->oneOffTotal();
                }
            }

            $headcount = $latest === null ? 0 : $latest->lines->filter($matches)->filter(fn (HrPayrollRunLine $line): bool => (float) $line->days_paid > 0)->count();
            $toDate = round((float) $budget->annual_cost * $months / 12, 2);
            $actual = round($actual, 2);

            $result[] = [
                'budget' => $budget,
                'months' => $months,
                'budget_to_date' => $toDate,
                'actual_cost' => $actual,
                'actual_headcount' => $headcount,
                'difference' => round($toDate - $actual, 2),
            ];
        }

        usort($result, fn (array $a, array $b): int => [(string) $a['budget']->company?->name, (string) $a['budget']->costCentre?->code] <=> [(string) $b['budget']->company?->name, (string) $b['budget']->costCentre?->code]);

        return $result;
    }

    /** @return array{cost_centre_id: int|null, currency: string, headcount: int, gross: float, provisions: float, bonus: float, expenses: float, settlement: float, one_offs: float} */
    private function blank(?int $costCentreId, string $currency): array
    {
        return ['cost_centre_id' => $costCentreId, 'currency' => $currency, 'headcount' => 0, 'gross' => 0.0, 'provisions' => 0.0, 'bonus' => 0.0, 'expenses' => 0.0, 'settlement' => 0.0, 'one_offs' => 0.0];
    }
}
