<?php

namespace App\Hr\Payroll;

use App\Models\HrCompany;
use App\Models\HrLoanRecovery;
use App\Models\HrPayComponent;
use App\Models\HrPayrollRun;
use App\Models\HrPayrollRunLine;
use App\Models\User;
use App\Notifications\HrNotice;
use Illuminate\Support\Facades\DB;

/**
 * Pays a run from here, for a company whose payroll is worked out in this system (HrCompany::payroll_engine). Each line
 * of the run is taken from gross to net (GrossToNet) out of what the run gathered: the four parts of pay on the staff
 * file, the person's pay structure in force at month end, the days paid, unpaid days, approved overtime, expenses, bonus,
 * final settlement and one-off lines, the next instalment of each loan, and a shortfall carried from an earlier run that
 * was paid. The working is kept on the line, worked out again each time the run changes, and so is frozen once the run
 * is approved and paid. When the run is marked paid (sent), each person's payslip is released and they are told.
 * For a company paid by an outside provider nothing here runs and the run is exactly as before.
 */
final class PayrollEngine
{
    /** What a carried shortfall is recorded as among the items a run took in. */
    public const ITEM_SHORTFALL = 'shortfall';

    public function __construct(
        private readonly PayComponents $components,
        private readonly PayStructures $structures,
        private readonly Loans $loans,
    ) {}

    /** Whether the run's company works its payroll out here. */
    public static function isOn(HrPayrollRun $run): bool
    {
        $company = $run->relationLoaded('company') ? $run->company : null;

        if ($company === null || ! array_key_exists('payroll_engine', $company->getAttributes())) {
            $run->setRelation('company', HrCompany::query()->find($run->company_id));
        }

        return (bool) $run->company?->payroll_engine;
    }

    /** Works out every line of the run again. */
    public function calculateRun(HrPayrollRun $run): void
    {
        if (! self::isOn($run)) {
            return;
        }

        foreach ($run->lines()->with('user.employeeProfile')->get() as $line) {
            $this->calculateLine($run, $line);
        }
    }

    /** Works out one line from gross to net and keeps the instalments and the shortfall it takes. */
    public function calculateLine(HrPayrollRun $run, HrPayrollRunLine $line): void
    {
        if (! self::isOn($run)) {
            return;
        }

        $components = $this->components->forCompany($run->company_id);
        $person = $line->user ?? User::query()->with('employeeProfile')->findOrFail($line->user_id);
        $amounts = [];
        $off = [];
        $flags = [];

        foreach ($components as $component) {
            if ($component->isPayPart()) {
                $amounts[$component->code] = (float) ($line->{$component->system_key} ?? 0);
            }
        }

        $structure = $this->structures->at($person, $run->monthEnd());

        if ($structure !== null && ! $run->isOffCycle()) {
            if ($structure->currency === $line->currency) {
                $personal = $components->filter(fn (HrPayComponent $component): bool => $component->isPersonal())->pluck('code')->all();
                $amounts += array_intersect_key($structure->amounts(), array_flip($personal));
                $off = $structure->off();
            } else {
                $flags[] = 'The pay structure is in '.$structure->currency.' and the pay in '.$line->currency.', so the structure\'s components are left out.';
            }
        }

        $byCode = $components->keyBy('code');
        $oneOffs = array_map(fn (array $item): array => [
            'label' => (string) $item['label'],
            'amount' => (float) $item['amount'],
            'component' => $item['component'] ?? null,
            'wps' => $byCode->get((string) ($item['component'] ?? ''))?->wps_part ?? HrPayComponent::WPS_VARIABLE,
        ], $line->oneOffItems());

        $due = $this->loans->dueFor($run, $line);
        $shortfalls = $run->isOffCycle() ? [] : $this->shortfallsCarried($run, $line);

        $result = GrossToNet::calculate([
            'currency' => $line->currency,
            'days_in_month' => (int) $line->days_in_month,
            'days_paid' => (float) $line->days_paid,
            'unpaid_days' => (float) $line->unpaid_days,
            'overtime_hours' => $line->overtime_hours === null ? null : (float) $line->overtime_hours,
            'overtime_bands' => $line->overtimeBands(),
            'components' => $components,
            'amounts' => $amounts,
            'off' => $off,
            'expenses' => $line->amount('expenses'),
            'bonus' => $line->amount('bonus'),
            'settlement' => $line->amount('settlement'),
            'one_offs' => $oneOffs,
            'shortfall_in' => array_sum($shortfalls) / 100,
            'loans' => array_map(fn (array $loan): array => ['id' => $loan['id'], 'label' => $loan['label'], 'due' => $loan['due']], $due),
        ]);

        $left = $person->employeeProfile?->left_on;

        if ($left !== null && $left->lte($run->monthEnd())) {
            foreach ($due as $loan) {
                $owed = $loan['left_after'] + GrossToNet::cents($loan['due']) - GrossToNet::cents($result['loans'][$loan['id']] ?? '0');

                if ($owed > 0) {
                    $flags[] = $loan['label'].': '.GrossToNet::money($owed).' is still owed by a leaver. Recover it in the final settlement.';
                }
            }
        }

        $result['flags'] = [...$flags, ...$result['flags']];

        DB::transaction(function () use ($run, $line, $result, $shortfalls): void {
            $line->calculation = json_encode($result, JSON_THROW_ON_ERROR);
            $line->net_pay = $result['net'];
            $line->save();

            HrLoanRecovery::query()->where('run_line_id', $line->id)->delete();

            foreach ($result['loans'] as $loanId => $amount) {
                if (GrossToNet::cents($amount) > 0) {
                    HrLoanRecovery::query()->create(['loan_id' => $loanId, 'run_id' => $run->id, 'run_line_id' => $line->id, 'amount' => $amount]);
                }
            }

            DB::table(PayrollRuns::ITEMS)->where('run_line_id', $line->id)->where('source_type', self::ITEM_SHORTFALL)->delete();

            foreach ($shortfalls as $sourceLineId => $cents) {
                DB::table(PayrollRuns::ITEMS)->insert([
                    'run_id' => $run->id,
                    'run_line_id' => $line->id,
                    'source_type' => self::ITEM_SHORTFALL,
                    'source_id' => $sourceLineId,
                    'amount' => GrossToNet::money($cents),
                    'month' => $run->monthStart()->toDateString(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }

    /**
     * Releases the payslips of a run that has just been marked paid, tells each person, and closes the loans it paid
     * off. Does nothing for a company paid by an outside provider.
     */
    public function release(HrPayrollRun $run): void
    {
        if (! self::isOn($run) || $run->payslips_released_at !== null) {
            return;
        }

        $run->update(['payslips_released_at' => now()]);
        $this->loans->closePaidOff($run);

        foreach ($run->lines()->with('user')->get() as $line) {
            if ($line->calculationResult() === null || $line->user === null) {
                continue;
            }

            $line->user->notify(new HrNotice(
                HrNotice::PAYSLIP_READY,
                'Your payslip for '.$run->period().' is ready',
                'Open it to see your pay and print it.',
                route('hr.payslips.show', $line),
            ));
        }
    }

    /**
     * The shortfalls carried to this line: those of the person's earlier lines in paid runs that no other run has
     * taken, in cents by the line they came from.
     *
     * @return array<int, int>
     */
    private function shortfallsCarried(HrPayrollRun $run, HrPayrollRunLine $line): array
    {
        $taken = DB::table(PayrollRuns::ITEMS)->where('source_type', self::ITEM_SHORTFALL)->where('run_id', '!=', $run->id)->pluck('source_id')->map(fn ($id): int => (int) $id)->all();

        $earlier = HrPayrollRunLine::query()
            ->where('user_id', $line->user_id)
            ->whereKeyNot($line->id)
            ->whereNotIn('id', $taken)
            ->whereNotNull('calculation')
            ->whereHas('run', fn ($paid) => $paid->whereIn('status', [HrPayrollRun::SENT, HrPayrollRun::LOCKED])
                ->where(fn ($before) => $before->where('year', '<', $run->year)->orWhere(fn ($same) => $same->where('year', $run->year)->where('month', '<=', $run->month))))
            ->orderByDesc('id')
            ->limit(24)
            ->get();
        $carried = [];

        foreach ($earlier as $previous) {
            $cents = GrossToNet::cents($previous->calculationResult()['shortfall'] ?? 0);

            if ($cents > 0) {
                $carried[$previous->id] = $cents;
            }
        }

        return $carried;
    }
}
