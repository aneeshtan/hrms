<?php

namespace App\Http\Controllers\Hr;

use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Rewards\Bonuses;
use App\Hr\Rewards\MeritMatrix;
use App\Hr\Rewards\PayPosition;
use App\Http\Controllers\Controller;
use App\Models\HrBonusRun;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** The yearly bonus: its rules, runs prepared by one person in HR and approved by another, and the payroll file. */
class BonusController extends Controller
{
    public function __construct(private readonly Bonuses $bonuses) {}

    public function saveRules(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'basis' => ['required', Rule::in(array_keys(HrBonusRun::BASES))],
            'cutoff' => ['required', 'string', 'regex:/^\d{2}-\d{2}$/'],
            'multipliers' => ['required', 'array'],
            'multipliers.*' => ['required', 'numeric', 'min:0', 'max:5'],
            'months_override' => ['nullable', 'array', 'max:200'],
            'months_override.*.company_id' => ['nullable', 'integer', Rule::exists('hr_companies', 'id')],
            'months_override.*.grade_id' => ['nullable', 'integer', Rule::exists('hr_grades', 'id')],
            'months_override.*.months' => ['nullable', 'numeric', 'min:0', 'max:24'],
        ], ['cutoff.regex' => 'Write the cut-off as month-day, for example 10-01 for 1 October.']);

        $this->bonuses->saveRules(['months_override' => array_values($input['months_override'] ?? [])] + $input, $request->user());

        return redirect()->to(route('hr.rewards.index').'#bonus')->with('hr_status', 'The bonus rules are saved. They apply to runs prepared from now on.');
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'pay_on' => ['required', 'date'],
            'basis' => ['nullable', Rule::in(array_keys(HrBonusRun::BASES))],
            'joined_before' => ['nullable', 'date'],
            'company_id' => ['nullable', 'integer', Rule::exists('hr_companies', 'id')],
        ]);

        try {
            $run = $this->bonuses->prepare($input, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.rewards.index').'#bonus')->with('hr_error', $denied->getMessage())->withInput();
        }

        return redirect()->route('hr.rewards.bonus.show', $run)->with('hr_status', 'The bonus of '.$run->year.' is prepared. Someone else in HR, or an administrator, approves it.');
    }

    public function show(Request $request, HrBonusRun $run, PayPosition $position): View
    {
        $this->bonuses->authorizeRun($run, $request->user());

        $lines = $this->bonuses->lines($run);
        $position->noteListViewed($request->user(), 'bonus run '.$run->id, $lines->count(), ['bonus']);
        $totals = [];

        foreach ($lines->where('eligible', true) as $line) {
            $totals[$line->currency] = round(($totals[$line->currency] ?? 0) + (float) $line->amount, 2);
        }

        return view('hr.rewards.bonus', [
            'run' => $run->load(['preparer:id,name', 'approver:id,name']),
            'lines' => $lines,
            'totals' => $totals,
            'bands' => MeritMatrix::BONUS_BANDS,
            'viewer' => $request->user(),
        ]);
    }

    public function recalculate(Request $request, HrBonusRun $run): RedirectResponse
    {
        try {
            $this->bonuses->recalculate($run, $request->user());
        } catch (LeaveDenied $denied) {
            return back()->with('hr_error', $denied->getMessage());
        }

        return back()->with('hr_status', 'The bonus is worked out again.');
    }

    public function approve(Request $request, HrBonusRun $run): RedirectResponse
    {
        try {
            $this->bonuses->approve($run, $request->user());
        } catch (LeaveDenied $denied) {
            return back()->with('hr_error', $denied->getMessage());
        }

        return back()->with('hr_status', 'The bonus of '.$run->year.' is approved. Download the file for payroll.');
    }

    public function download(Request $request, HrBonusRun $run): Response
    {
        try {
            $csv = $this->bonuses->payrollCsv($run, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.rewards.bonus.show', $run)->with('hr_error', $denied->getMessage());
        }

        return response()->streamDownload(function () use ($csv): void {
            echo $csv;
        }, 'bonus-'.$run->year.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
    }
}
