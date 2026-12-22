<?php

namespace App\Http\Controllers\Hr;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Org\Organisation;
use App\Hr\Org\Pay;
use App\Hr\Payroll\BankFiles;
use App\Hr\Payroll\FinanceHandoff;
use App\Hr\Payroll\GrossToNet;
use App\Hr\Payroll\PayAccess;
use App\Hr\Payroll\PayComponents;
use App\Hr\Payroll\PayrollEngine;
use App\Hr\Payroll\PayrollRuns;
use App\Hr\Payroll\Provisions;
use App\Http\Controllers\Controller;
use App\Models\HrBudget;
use App\Models\HrCompany;
use App\Models\HrPayComponent;
use App\Models\HrPayrollRun;
use App\Models\HrPayrollRunLine;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Payroll support for Manage HR: the monthly inputs sent to each company's payroll provider, provisions for gratuity
 * and leave, and the cost hand-off and budgets for Finance. Every page shows pay, so it takes HR whose access includes
 * pay, and shows only the companies that access covers. Nobody else sees any of it.
 */
class PayrollController extends Controller
{
    public function __construct(
        private readonly PayrollRuns $runs,
        private readonly Provisions $provisions,
        private readonly FinanceHandoff $finance,
        private readonly Organisation $organisation,
        private readonly PayAccess $payAccess,
        private readonly PayComponents $components,
        private readonly BankFiles $bankFiles,
    ) {}

    public function index(Request $request): View
    {
        $this->authorizePayroll($request);

        $year = $this->year($request);
        $companies = $this->companies($request);

        return view('hr.payroll.index', [
            'runs' => $this->runs->recent($request->user()),
            'companies' => $companies,
            'costCentres' => $this->organisation->costCentres()->filter(fn ($centre): bool => $centre->company_id === null || $companies->contains('id', $centre->company_id))->values(),
            'year' => $year,
            'defaultMonth' => LeaveDesk::today()->startOfMonth()->format('Y-m'),
            'engineCompanies' => HrCompany::query()->whereIn('id', $companies->pluck('id'))->where('payroll_engine', true)->orderBy('name')->get(['id', 'name']),
            'budgets' => $this->finance->budgetVsActual($year, null, $this->payAccess->scope($request->user())),
            'hasAttendance' => PayrollRuns::hasAttendance(),
            'hasExpenses' => PayrollRuns::hasExpenses(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizePayroll($request);

        $input = $request->validate([
            'company_id' => ['required', 'integer', Rule::exists('hr_companies', 'id')],
            'month' => ['required', 'date_format:Y-m'],
            'include_branches' => ['nullable', 'boolean'],
        ]);
        $month = CarbonImmutable::createFromFormat('!Y-m', $input['month']);

        try {
            $run = $this->runs->open(HrCompany::query()->findOrFail($input['company_id']), $month->year, $month->month, $request->user(), (bool) ($input['include_branches'] ?? false));
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.payroll.index')->with('hr_error', $denied->getMessage())->withInput();
        }

        return redirect()->route('hr.payroll.runs.show', $run)->with('hr_status', 'The payroll inputs for '.$run->period().' are gathered. Someone else in HR, or an administrator, checks them.');
    }

    public function show(Request $request, HrPayrollRun $run): View
    {
        $this->runs->authorizeRun($run, $request->user());

        $run->load(['company:id,name,country,currency,payroll_engine,wps_employer_id,wps_bank_code', 'preparer:id,name', 'checker:id,name', 'sender:id,name', 'locker:id,name']);
        $lines = $this->runs->lines($run, $request->user());
        $totals = [];

        foreach ($lines as $line) {
            $sum = $totals[$line->currency] ?? ['gross' => 0.0, 'bonus' => 0.0, 'expenses' => 0.0, 'settlement' => 0.0, 'one_offs' => 0.0];
            $sum['gross'] += $line->amount('gross');
            $sum['bonus'] += $line->amount('bonus');
            $sum['expenses'] += $line->amount('expenses');
            $sum['settlement'] += $line->amount('settlement');
            $sum['one_offs'] += $line->oneOffTotal();
            $totals[$line->currency] = $sum;
        }

        $engine = PayrollEngine::isOn($run);
        $netTotals = [];

        foreach ($engine ? $lines : [] as $line) {
            $result = $line->calculationResult();

            if ($result === null) {
                continue;
            }

            $sum = $netTotals[$line->currency] ?? ['gross' => 0, 'deductions' => 0, 'employer' => 0, 'net' => 0, 'shortfall' => 0];
            $sum['gross'] += GrossToNet::cents($result['gross']);
            $sum['deductions'] += GrossToNet::cents($result['total_deductions']);
            $sum['employer'] += GrossToNet::cents($result['employer_cost']);
            $sum['net'] += GrossToNet::cents($result['net']);
            $sum['shortfall'] += GrossToNet::cents($result['shortfall']);
            $netTotals[$line->currency] = $sum;
        }

        return view('hr.payroll.run', [
            'run' => $run,
            'lines' => $lines,
            'totals' => $totals,
            'engine' => $engine,
            'netTotals' => $netTotals,
            'oneOffComponents' => $engine ? $this->components->forCompany($run->company_id)->where('recurrence', HrPayComponent::ONE_OFF)->where('is_active', true)->values() : collect(),
            'bankProblems' => $engine && $run->isApproved() ? $this->bankFiles->problems($run, true) : [],
            'companyProblems' => $engine && $run->isApproved() ? $this->bankFiles->companyProblems($run) : [],
            'viewer' => $request->user(),
            'checkRefusal' => $this->runs->checkRefusal($request->user(), $run),
            'otherCurrencyBonuses' => $lines->filter(fn (HrPayrollRunLine $line): bool => PayrollRuns::hasOtherCurrencyBonus($line))->count(),
            'hasAttendance' => PayrollRuns::hasAttendance(),
            'hasExpenses' => PayrollRuns::hasExpenses(),
        ]);
    }

    public function assemble(Request $request, HrPayrollRun $run): RedirectResponse
    {
        return $this->act(fn () => $this->runs->assemble($run, $request->user()), 'The lines are gathered again from what is on file now. The run is a draft until someone else checks it.');
    }

    public function storeOneOff(Request $request, HrPayrollRun $run, HrPayrollRunLine $line): RedirectResponse
    {
        $this->runs->authorizeRun($run, $request->user());
        abort_unless($line->run_id === $run->id, 404);

        $input = $request->validate([
            'label' => ['required_without:component', 'nullable', 'string', 'max:120'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:10000000'],
            'direction' => ['required', Rule::in(['allowance', 'deduction'])],
            'component' => ['nullable', 'string', 'max:20'],
        ]);

        return $this->act(fn () => $this->runs->addOneOff($run, $line, $input, $request->user()), 'The one-off '.$input['direction'].' is added. The run is a draft until someone else checks it.');
    }

    public function destroyOneOff(Request $request, HrPayrollRun $run, HrPayrollRunLine $line, int $index): RedirectResponse
    {
        $this->runs->authorizeRun($run, $request->user());
        abort_unless($line->run_id === $run->id, 404);

        return $this->act(fn () => $this->runs->removeOneOff($run, $line, $index, $request->user()), 'The one-off line is removed. The run is a draft until someone else checks it.');
    }

    public function check(Request $request, HrPayrollRun $run): RedirectResponse
    {
        return $this->act(fn () => $this->runs->check($run, $request->user()), 'The run is checked. Send the file to the provider, then mark it sent.');
    }

    public function sent(Request $request, HrPayrollRun $run): RedirectResponse
    {
        $this->runs->authorizeRun($run, $request->user());

        $input = $request->validate(['note' => ['required', 'string', 'max:300']], ['note.required' => 'Say how and to whom the file was sent.']);

        return $this->act(fn () => $this->runs->markSent($run, $input['note'], $request->user()), 'The run is marked sent to the provider.');
    }

    public function lock(Request $request, HrPayrollRun $run): RedirectResponse
    {
        return $this->act(fn () => $this->runs->lock($run, $request->user()), 'The run is locked.');
    }

    public function export(Request $request, HrPayrollRun $run): Response
    {
        $this->runs->authorizeRun($run, $request->user());

        $run->load('company:id,name');
        $csv = $this->runs->csv($run, $request->user());

        return $this->download($csv, 'payroll-'.str($run->company?->name ?? 'company')->slug().'-'.$run->monthStart()->format('Y-m').'.csv');
    }

    public function provisions(Request $request, AuditLogger $audit): View
    {
        $this->authorizePayroll($request);

        [$company, $month] = $this->companyAndMonth($request, LeaveDesk::today()->subMonthNoOverflow());
        $result = $company === null ? null : $this->provisions->forMonth($company, $month->year, $month->month);

        if ($result !== null) {
            $audit->record(Pay::VIEWED, $request->user(), 'hr_company', $company->id, null, null, ['shown' => ['provisions'], 'period' => $month->format('Y-m'), 'count' => count($result['rows'])]);
        }

        return view('hr.payroll.provisions', [
            'companies' => $this->companies($request),
            'company' => $company,
            'month' => $month,
            'result' => $result,
        ]);
    }

    public function snapshot(Request $request): RedirectResponse
    {
        $this->authorizePayroll($request);

        $input = $request->validate([
            'company_id' => ['required', 'integer', Rule::exists('hr_companies', 'id')],
            'month' => ['required', 'date_format:Y-m'],
        ]);
        $month = CarbonImmutable::createFromFormat('!Y-m', $input['month']);
        $this->payAccess->authorizeCompany($request->user(), (int) $input['company_id']);

        try {
            $count = $this->provisions->takeSnapshot(HrCompany::query()->findOrFail($input['company_id']), $month->year, $month->month, $request->user());
        } catch (LeaveDenied $denied) {
            return back()->with('hr_error', $denied->getMessage());
        }

        return back()->with('hr_status', 'The month-end snapshot of '.$month->format('F Y').' is kept for '.$count.' '.($count === 1 ? 'person' : 'people').'.');
    }

    public function finance(Request $request): View
    {
        $this->authorizePayroll($request);

        [$company, $month] = $this->companyAndMonth($request, LeaveDesk::today()->subMonthNoOverflow());

        return view('hr.payroll.finance', [
            'companies' => $this->companies($request),
            'company' => $company,
            'month' => $month,
            'run' => $company === null ? null : $this->finance->run($company, $month->year, $month->month),
            'rows' => $company === null ? [] : $this->finance->summary($company, $month->year, $month->month),
            'provisionsStatus' => $company === null ? null : $this->finance->provisionsStatus($company, $month->year, $month->month),
            'budgets' => $company === null ? [] : $this->finance->budgetVsActual($month->year, $company->id),
        ]);
    }

    public function financeExport(Request $request): Response
    {
        $this->authorizePayroll($request);

        [$company, $month] = $this->companyAndMonth($request, LeaveDesk::today()->subMonthNoOverflow());
        abort_if($company === null, 404);

        try {
            $csv = $this->finance->csv($company, $month->year, $month->month, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.payroll.finance', ['company' => $company->id, 'month' => $month->format('Y-m')])->with('hr_error', $denied->getMessage());
        }

        return $this->download($csv, 'staff-cost-'.str($company->name)->slug().'-'.$month->format('Y-m').'.csv');
    }

    public function storeBudget(Request $request): RedirectResponse
    {
        $this->authorizePayroll($request);

        $input = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'company_id' => ['required', 'integer', Rule::exists('hr_companies', 'id')],
            'cost_centre_id' => ['nullable', 'integer', Rule::exists('hr_cost_centres', 'id')],
            'headcount' => ['required', 'integer', 'min:0', 'max:100000'],
            'annual_cost' => ['required', 'numeric', 'min:0', 'max:999999999999'],
            'currency' => ['nullable', 'string', 'size:3', 'alpha'],
        ]);
        $this->payAccess->authorizeCompany($request->user(), (int) $input['company_id']);

        try {
            $this->finance->saveBudget($input, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.payroll.index', ['year' => $input['year']]).'#budgets')->with('hr_error', $denied->getMessage())->withInput();
        }

        return redirect()->to(route('hr.payroll.index', ['year' => $input['year']]).'#budgets')->with('hr_status', 'The budget is saved.');
    }

    public function destroyBudget(Request $request, HrBudget $budget): RedirectResponse
    {
        $this->authorizePayroll($request);

        $this->payAccess->authorizeCompany($request->user(), $budget->company_id);
        $year = $budget->year;
        $this->finance->removeBudget($budget, $request->user());

        return redirect()->to(route('hr.payroll.index', ['year' => $year]).'#budgets')->with('hr_status', 'The budget is removed.');
    }

    /** Runs a change to a run and goes back with its outcome. */
    private function act(callable $change, string $done): RedirectResponse
    {
        try {
            $change();
        } catch (LeaveDenied $denied) {
            return back()->with('hr_error', $denied->getMessage());
        }

        return back()->with('hr_status', $done);
    }

    private function download(string $csv, string $name): Response
    {
        return response()->streamDownload(function () use ($csv): void {
            echo $csv;
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** HR at all, and HR whose access includes pay for somebody: every payroll page shows pay. */
    private function authorizePayroll(Request $request): void
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizeAny($request->user());
    }

    /**
     * The companies whose pay the person works with, by name.
     *
     * @return Collection<int, HrCompany>
     */
    private function companies(Request $request): Collection
    {
        return $this->payAccess->companies($request->user());
    }

    /** @return array{0: HrCompany|null, 1: CarbonImmutable} The company and month asked for, else the first company and the default month. */
    private function companyAndMonth(Request $request, CarbonImmutable $defaultMonth): array
    {
        $monthInput = (string) $request->query('month', '');
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $monthInput) === 1 ? CarbonImmutable::createFromFormat('!Y-m', $monthInput) : $defaultMonth->startOfMonth();
        $companyId = (int) $request->query('company', 0);
        $company = $companyId > 0 ? HrCompany::query()->find($companyId) : $this->companies($request)->first();

        if ($company !== null) {
            $this->payAccess->authorizeCompany($request->user(), $company);
        }

        return [$company, $month];
    }

    private function year(Request $request): int
    {
        $year = (int) $request->query('year', 0);

        return $year >= 2000 && $year <= 2100 ? $year : LeaveDesk::today()->year;
    }
}
