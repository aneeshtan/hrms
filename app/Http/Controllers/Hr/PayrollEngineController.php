<?php

namespace App\Http\Controllers\Hr;

use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Payroll\BankFiles;
use App\Hr\Payroll\Loans;
use App\Hr\Payroll\PayAccess;
use App\Hr\Payroll\PayComponents;
use App\Hr\Payroll\PayrollRuns;
use App\Hr\Payroll\PayStructures;
use App\Http\Controllers\Controller;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrLoan;
use App\Models\HrPayComponent;
use App\Models\HrPayrollRun;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * The payroll engine pages for HR whose access includes pay: a company's pay components and payroll settings,
 * off-cycle runs, loans and salary advances, a person's pay structure, and the bank files of an approved run. Each
 * shows and changes only the companies and people that access covers.
 */
class PayrollEngineController extends Controller
{
    public function __construct(
        private readonly PayComponents $components,
        private readonly PayStructures $structures,
        private readonly Loans $loans,
        private readonly PayrollRuns $runs,
        private readonly BankFiles $bankFiles,
        private readonly PayAccess $payAccess,
    ) {}

    public function components(Request $request): View
    {
        $this->authorizePayroll($request);

        $companies = $this->payAccess->companies($request->user());
        $companyId = (int) $request->query('company', 0);
        $company = HrCompany::query()->find($companyId > 0 ? $companyId : $companies->first()?->id);

        if ($company !== null) {
            $this->payAccess->authorizeCompany($request->user(), $company);
        }

        return view('hr.payroll.components', [
            'companies' => $companies,
            'company' => $company,
            'components' => $company === null ? collect() : $this->components->forCompany($company),
        ]);
    }

    public function storeComponent(Request $request): RedirectResponse
    {
        $this->authorizePayroll($request);

        $input = $request->validate($this->componentRules(true));
        $company = HrCompany::query()->findOrFail($input['company_id']);

        try {
            $this->components->save($company, null, $input, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->backTo($company)->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->backTo($company)->with('hr_status', 'The component is added.');
    }

    public function updateComponent(Request $request, HrPayComponent $component): RedirectResponse
    {
        $this->authorizePayroll($request);

        $company = HrCompany::query()->findOrFail($component->company_id);
        $this->payAccess->authorizeCompany($request->user(), $company);
        $input = $request->validate($this->componentRules(false));

        try {
            $this->components->save($company, $component, $input, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->backTo($company)->with('hr_error', $denied->getMessage());
        }

        return $this->backTo($company)->with('hr_status', $component->name.' is saved.');
    }

    public function saveSettings(Request $request, HrCompany $company): RedirectResponse
    {
        $this->authorizePayroll($request);
        $this->payAccess->authorizeCompany($request->user(), $company);

        $input = $request->validate([
            'payroll_engine' => ['nullable', 'boolean'],
            'wps_employer_id' => ['nullable', 'string', 'max:20'],
            'wps_bank_code' => ['nullable', 'string', 'max:12'],
        ]);

        try {
            $this->components->saveSettings($company, $input, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->backTo($company)->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->backTo($company)->with('hr_status', 'The payroll settings of '.$company->name.' are saved.');
    }

    public function storeOffCycle(Request $request): RedirectResponse
    {
        $this->authorizePayroll($request);

        $input = $request->validate([
            'company_id' => ['required', 'integer', Rule::exists('hr_companies', 'id')],
            'month' => ['required', 'date_format:Y-m'],
            'title' => ['required', 'string', 'max:120'],
            'employee_nos' => ['required', 'string', 'max:20000'],
            'include_branches' => ['nullable', 'boolean'],
            'component' => ['nullable', 'string', 'max:20'],
            'amount' => ['nullable', 'required_with:component', 'numeric', 'gt:0', 'max:10000000'],
        ], ['employee_nos.required' => 'List the employee numbers of the people to pay.']);

        $company = HrCompany::query()->findOrFail($input['company_id']);
        $this->payAccess->authorizeCompany($request->user(), $company);
        $month = CarbonImmutable::createFromFormat('!Y-m', $input['month']);
        $includeBranches = (bool) ($input['include_branches'] ?? false);
        $companyIds = $includeBranches ? PayAccess::withBranches($company->id) : [$company->id];
        $numbers = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/', $input['employee_nos']) ?: []))));
        $found = EmployeeProfile::query()->whereIn('company_id', $companyIds)->whereIn('employee_no', $numbers)->pluck('user_id', 'employee_no');
        $unknown = array_diff($numbers, $found->keys()->all());

        if ($unknown !== []) {
            return redirect()->to(route('hr.payroll.index').'#off-cycle')->with('hr_error', 'Not on the staff of '.$company->name.': '.implode(', ', array_slice($unknown, 0, 20)).'.')->withInput();
        }

        $first = null;

        if (($input['component'] ?? '') !== '') {
            $component = HrPayComponent::query()->where('company_id', $company->id)->where('code', $input['component'])->where('recurrence', HrPayComponent::ONE_OFF)->first();

            if ($component === null) {
                return redirect()->to(route('hr.payroll.index').'#off-cycle')->with('hr_error', 'Choose one of the company\'s one-off components.')->withInput();
            }

            $first = ['label' => $component->name, 'amount' => (float) $input['amount'], 'component' => $component->code];
        }

        try {
            $run = $this->runs->openOffCycle($company, $month->year, $month->month, $input['title'], $found->values()->map(fn ($id): int => (int) $id)->all(), $request->user(), $first, $includeBranches);
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.payroll.index').'#off-cycle')->with('hr_error', $denied->getMessage())->withInput();
        }

        return redirect()->route('hr.payroll.runs.show', $run)->with('hr_status', 'The off-cycle run is open. Add or change each person\'s one-off lines; someone else in HR then checks it.');
    }

    public function loans(Request $request): View
    {
        $this->authorizePayroll($request);

        $loans = $this->loans->forScope($request->user());

        return view('hr.payroll.loans', [
            'loans' => $loans,
            'balances' => $loans->mapWithKeys(fn (HrLoan $loan): array => [$loan->id => $this->loans->balance($loan)]),
            'leavers' => $loans->filter(fn (HrLoan $loan): bool => $this->loans->isLeaverBalance($loan))->pluck('id')->all(),
            'viewer' => $request->user(),
            'defaultMonth' => LeaveDesk::today()->startOfMonth()->format('Y-m'),
        ]);
    }

    public function storeLoan(Request $request): RedirectResponse
    {
        $this->authorizePayroll($request);

        $input = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'kind' => ['required', Rule::in(array_keys(HrLoan::KINDS))],
            'amount' => ['required', 'numeric', 'gt:0', 'max:10000000'],
            'currency' => ['nullable', 'string', 'alpha', 'size:3'],
            'instalments' => ['required', 'integer', 'min:1', 'max:120'],
            'starts_on' => ['required', 'date_format:Y-m'],
            'reason' => ['required', 'string', 'max:200'],
        ]);
        $person = User::query()->with('employeeProfile.company')->findOrFail($input['user_id']);

        try {
            $loan = $this->loans->record($person, $input, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.payroll.loans')->with('hr_error', $denied->getMessage())->withInput();
        }

        return redirect()->to(route('hr.payroll.loans').'#loan-'.$loan->id)->with('hr_status', 'The '.lcfirst($loan->kindLabel()).' to '.$person->name.' is recorded. Someone else in HR approves it.');
    }

    public function approveLoan(Request $request, HrLoan $loan): RedirectResponse
    {
        return $this->loanAction(fn () => $this->loans->approve($loan, $request->user()), $loan, 'Approved. Payroll runs take the instalments from '.$loan->starts_on->format('F Y').'.');
    }

    public function declineLoan(Request $request, HrLoan $loan): RedirectResponse
    {
        $note = (string) ($request->validate(['note' => ['nullable', 'string', 'max:300']])['note'] ?? '');

        return $this->loanAction(fn () => $this->loans->decline($loan, $note, $request->user()), $loan, 'Declined.');
    }

    public function settleLoan(Request $request, HrLoan $loan): RedirectResponse
    {
        $input = $request->validate(['how' => ['required', Rule::in(['payroll', 'cash'])], 'note' => ['nullable', 'string', 'max:300']]);

        return $input['how'] === 'payroll'
            ? $this->loanAction(fn () => $this->loans->settleThroughPayroll($loan, $request->user()), $loan, 'The next payroll run takes the whole balance.')
            : $this->loanAction(fn () => $this->loans->requestCashSettlement($loan, (string) ($input['note'] ?? ''), $request->user()), $loan, 'The cash settlement is recorded. Someone else in HR confirms it.');
    }

    public function confirmSettlement(Request $request, HrLoan $loan): RedirectResponse
    {
        return $this->loanAction(fn () => $this->loans->confirmCashSettlement($loan, $request->user()), $loan, 'The cash settlement is confirmed and the loan is closed.');
    }

    public function storeStructure(Request $request, User $member): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_if($member->role?->isMachine(), 404);
        $member->loadMissing('employeeProfile');
        $this->payAccess->authorizePerson($request->user(), $member);

        $input = $request->validate([
            'effective_on' => ['required', 'date', 'after:-10 years', 'before:+2 years'],
            'currency' => ['required', 'string', 'alpha', 'size:3'],
            'amounts' => ['nullable', 'array'],
            'amounts.*' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'off' => ['nullable', 'array'],
            'off.*' => ['string', 'max:20'],
            'reason' => ['required', 'string', 'max:200'],
        ], ['reason.required' => 'Say what the change is for.']);

        try {
            $structure = $this->structures->record($member, $input, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.people.file', $member).'#pay-structure')->with('hr_error', $denied->getMessage())->withInput();
        }

        return redirect()->to(route('hr.people.file', $member).'#pay-structure')->with('hr_status', $member->name.'\'s pay structure from '.$structure->effective_on->format('j M Y').' is recorded.');
    }

    public function wps(Request $request, HrPayrollRun $run): Response
    {
        try {
            [$content, $name] = $this->bankFiles->sif($run, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.payroll.runs.show', $run).'#bank-files')->with('hr_error', $denied->getMessage());
        }

        return $this->download($content, $name, 'text/plain; charset=UTF-8');
    }

    public function advice(Request $request, HrPayrollRun $run): Response
    {
        return $this->csv($run, fn () => $this->bankFiles->advice($run, $request->user()), 'bank-advice');
    }

    public function journal(Request $request, HrPayrollRun $run): Response
    {
        return $this->csv($run, fn () => $this->bankFiles->journal($run, $request->user()), 'payroll-journal');
    }

    private function csv(HrPayrollRun $run, callable $make, string $prefix): Response
    {
        try {
            $content = $make();
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.payroll.runs.show', $run).'#bank-files')->with('hr_error', $denied->getMessage());
        }

        $run->loadMissing('company:id,name');

        return $this->download($content, $prefix.'-'.str($run->company?->name ?? 'company')->slug().'-'.$run->monthStart()->format('Y-m').($run->isOffCycle() ? '-off-cycle-'.$run->off_cycle_no : '').'.csv', 'text/csv; charset=UTF-8');
    }

    private function loanAction(callable $change, HrLoan $loan, string $done): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizeAny(request()->user());

        try {
            $change();
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.payroll.loans').'#loan-'.$loan->id)->with('hr_error', $denied->getMessage());
        }

        return redirect()->to(route('hr.payroll.loans').'#loan-'.$loan->id)->with('hr_status', $done);
    }

    /** @return array<string, list<mixed>> */
    private function componentRules(bool $creating): array
    {
        return [
            'company_id' => $creating ? ['required', 'integer', Rule::exists('hr_companies', 'id')] : ['nullable'],
            'code' => $creating ? ['required', 'string', 'max:20'] : ['nullable'],
            'name' => ['required', 'string', 'max:80'],
            'kind' => ['nullable', Rule::in(array_keys(HrPayComponent::KINDS))],
            'method' => ['nullable', Rule::in(array_keys(HrPayComponent::METHODS))],
            'rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'recurrence' => ['nullable', Rule::in(array_keys(HrPayComponent::RECURRENCES))],
            'wps_part' => ['required', Rule::in(array_keys(HrPayComponent::WPS_PARTS))],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    private function download(string $content, string $name, string $type): Response
    {
        return response()->streamDownload(function () use ($content): void {
            echo $content;
        }, $name, ['Content-Type' => $type, 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function backTo(HrCompany $company): RedirectResponse
    {
        return redirect()->route('hr.payroll.components', ['company' => $company->id]);
    }

    /** HR at all, and HR whose access includes pay for somebody. */
    private function authorizePayroll(Request $request): void
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizeAny($request->user());
    }
}
