<?php

namespace App\Hr\Payroll;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Org\Pay;
use App\Hr\Rewards\SecondPerson;
use App\Models\HrLoan;
use App\Models\HrLoanRecovery;
use App\Models\HrPayrollRun;
use App\Models\HrPayrollRunLine;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Loans and salary advances, paid back out of pay. HR who sees the person's pay records one; a second person approves
 * it (never the person who recorded it, nor the borrower). From its first month on, each payroll run of the borrower's
 * company takes the next instalment: the amount divided by the number of instalments, rounded down to the cent, and
 * the last instalment whatever is left, so the instalments always add up to the loan exactly. An instalment that does
 * not fit in a month's pay is taken in part or not at all, and the loan runs longer. A loan can be settled early: in
 * full by the next run, or in cash, which a second person confirms. The balance counts only instalments of runs that
 * were paid (sent or locked). A leaver with a balance is flagged so it is recovered in the final settlement. Amounts
 * never go into the audit log or a notice.
 */
final class Loans
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PayAccess $payAccess,
        private readonly SecondPerson $second,
        private readonly Pay $pay,
    ) {}

    /**
     * The loans of the people whose pay the person works with, newest first.
     *
     * @return Collection<int, HrLoan>
     */
    public function forScope(User $actor): Collection
    {
        return $this->payAccess->scope($actor)->constrainByUser(HrLoan::query())
            ->with(['user:id,name', 'user.employeeProfile:id,user_id,employee_no,company_id,left_on', 'preparer:id,name', 'approver:id,name', 'recoveries.run:id,status,year,month'])
            ->orderByRaw("case when status in ('proposed', 'settling') then 0 when status = 'active' then 1 else 2 end")
            ->orderByDesc('id')
            ->limit(500)
            ->get();
    }

    /**
     * A person's own loans, newest first. The caller decides who may see them.
     *
     * @return Collection<int, HrLoan>
     */
    public function of(User $person): Collection
    {
        return HrLoan::query()->where('user_id', $person->id)->with('recoveries.run:id,status,year,month')->orderByDesc('id')->get();
    }

    /**
     * Records a loan or advance, waiting for a second person.
     *
     * @param  array{kind: string, amount: float|int|string, currency?: string|null, instalments: int|string, starts_on: string, reason: string}  $input  starts_on is a month, Y-m.
     */
    public function record(User $person, array $input, User $actor): HrLoan
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizePerson($actor, $person);

        if ($person->id === $actor->id) {
            throw new LeaveDenied('Someone else in HR records a loan to you.');
        }

        $amount = round((float) $input['amount'], 2);
        $instalments = (int) $input['instalments'];

        if ($amount <= 0) {
            throw new LeaveDenied('Enter an amount above zero.');
        }

        if ($instalments < 1 || $instalments > 120) {
            throw new LeaveDenied('A loan is paid back in 1 to 120 instalments.');
        }

        if (GrossToNet::cents($amount) < $instalments) {
            throw new LeaveDenied('Each instalment must be at least one cent.');
        }

        $profile = $person->employeeProfile;
        $currency = strtoupper((string) (($input['currency'] ?? null) ?: ($this->pay->current($person)?->currency ?? $profile?->company?->currency ?? 'USD')));

        $loan = HrLoan::query()->create([
            'user_id' => $person->id,
            'company_id' => $profile?->company_id,
            'kind' => array_key_exists($input['kind'], HrLoan::KINDS) ? $input['kind'] : 'loan',
            'currency' => $currency,
            'amount' => number_format($amount, 2, '.', ''),
            'instalments' => $instalments,
            'starts_on' => CarbonImmutable::createFromFormat('!Y-m', $input['starts_on'])->toDateString(),
            'reason' => mb_substr(trim($input['reason']), 0, 200),
            'status' => HrLoan::PROPOSED,
            'prepared_by' => $actor->id,
        ]);

        $this->audit->record('hr_loan_recorded', $actor, 'hr_loan', $loan->id, null, [
            'user_id' => $person->id, 'kind' => $loan->kind, 'instalments' => $instalments, 'starts_on' => $loan->starts_on->toDateString(),
        ]);
        $this->second->ask($actor, $loan->kindLabel().' to '.$person->name.' waits for approval', route('hr.payroll.loans').'#loan-'.$loan->id, $person);

        return $loan;
    }

    public function approve(HrLoan $loan, User $actor): HrLoan
    {
        $person = $this->authorizeLoan($loan, $actor);

        if ($loan->status !== HrLoan::PROPOSED) {
            throw new LeaveDenied('This '.lcfirst($loan->kindLabel()).' is not waiting for approval.');
        }

        $this->second->assertMayApprove($loan->prepared_by, $actor, 'this '.lcfirst($loan->kindLabel()), $person);
        $loan->update(['status' => HrLoan::ACTIVE, 'approved_by' => $actor->id, 'approved_at' => now()]);
        $this->audit->record('hr_loan_approved', $actor, 'hr_loan', $loan->id, null, ['prepared_by' => $loan->prepared_by]);

        $person->notify(new HrNotice(
            HrNotice::LOAN_DECIDED,
            'Your '.lcfirst($loan->kindLabel()).' is approved',
            'It is paid back in '.$loan->instalments.' '.($loan->instalments === 1 ? 'instalment' : 'monthly instalments').' from your pay from '.$loan->starts_on->format('F Y').'. The balance is on your file.',
            route('hr.people.file', $person).'#loans',
        ));

        return $loan;
    }

    /** Declines a loan waiting for approval, or a cash settlement waiting to be confirmed (the loan goes on). */
    public function decline(HrLoan $loan, string $note, User $actor): HrLoan
    {
        $person = $this->authorizeLoan($loan, $actor);

        if ($loan->status === HrLoan::SETTLING) {
            $this->second->assertMayApprove($loan->settlement_by, $actor, 'this cash settlement', $person);
            $loan->update(['status' => HrLoan::ACTIVE, 'cash_settled' => null, 'settlement_by' => null, 'note' => mb_substr(trim($note), 0, 300) ?: null]);
            $this->audit->record('hr_loan_settlement_declined', $actor, 'hr_loan', $loan->id);

            return $loan;
        }

        if ($loan->status !== HrLoan::PROPOSED) {
            throw new LeaveDenied('Only a loan waiting for approval can be declined.');
        }

        $this->second->assertMayApprove($loan->prepared_by, $actor, 'this '.lcfirst($loan->kindLabel()), $person);
        $loan->update(['status' => HrLoan::DECLINED, 'approved_by' => $actor->id, 'approved_at' => now(), 'note' => mb_substr(trim($note), 0, 300) ?: null]);
        $this->audit->record('hr_loan_declined', $actor, 'hr_loan', $loan->id);

        return $loan;
    }

    /** Asks the next payroll run to take the whole balance. Nothing leaves the company, so no second person is needed. */
    public function settleThroughPayroll(HrLoan $loan, User $actor): HrLoan
    {
        $this->authorizeLoan($loan, $actor);

        if ($loan->status !== HrLoan::ACTIVE) {
            throw new LeaveDenied('Only a loan being repaid can be settled early.');
        }

        $loan->update(['settle_next_run' => true]);
        $this->audit->record('hr_loan_settle_next_run', $actor, 'hr_loan', $loan->id);

        return $loan;
    }

    /** Records that the balance was paid back in cash; a second person confirms it before the loan closes. */
    public function requestCashSettlement(HrLoan $loan, string $note, User $actor): HrLoan
    {
        $person = $this->authorizeLoan($loan, $actor);

        if ($loan->status !== HrLoan::ACTIVE) {
            throw new LeaveDenied('Only a loan being repaid can be settled early.');
        }

        $balance = $this->balance($loan);

        if ($balance['scheduled'] > 0) {
            throw new LeaveDenied('A payroll run that is not paid yet takes an instalment of this loan. Settle it once that run is sent, or gather that run again after settling.');
        }

        if ($balance['balance'] <= 0) {
            throw new LeaveDenied('Nothing is left to pay back.');
        }

        $loan->update(['status' => HrLoan::SETTLING, 'cash_settled' => GrossToNet::money($balance['balance']), 'settlement_by' => $actor->id, 'note' => mb_substr(trim($note), 0, 300) ?: null]);
        $this->audit->record('hr_loan_settlement_requested', $actor, 'hr_loan', $loan->id);
        $this->second->ask($actor, 'Cash settlement of a '.lcfirst($loan->kindLabel()).' of '.$person->name.' to confirm', route('hr.payroll.loans').'#loan-'.$loan->id, $person);

        return $loan;
    }

    public function confirmCashSettlement(HrLoan $loan, User $actor): HrLoan
    {
        $person = $this->authorizeLoan($loan, $actor);

        if ($loan->status !== HrLoan::SETTLING) {
            throw new LeaveDenied('There is no cash settlement to confirm.');
        }

        $this->second->assertMayApprove($loan->settlement_by, $actor, 'this cash settlement', $person);
        $loan->update(['status' => HrLoan::SETTLED, 'settled_by' => $actor->id, 'settled_at' => now()]);
        $this->audit->record('hr_loan_settled', $actor, 'hr_loan', $loan->id, null, ['how' => 'cash', 'requested_by' => $loan->settlement_by]);

        return $loan;
    }

    /**
     * Where a loan stands, in cents: lent, taken by paid runs, taken by runs not paid yet, paid in cash, and the
     * balance still owed (lent less paid runs and cash).
     *
     * @return array{lent: int, recovered: int, scheduled: int, cash: int, balance: int, instalments_taken: int}
     */
    public function balance(HrLoan $loan): array
    {
        $recoveries = $loan->relationLoaded('recoveries') ? $loan->recoveries : $loan->recoveries()->with('run:id,status')->get();
        $recovered = 0;
        $scheduled = 0;
        $taken = 0;

        foreach ($recoveries as $recovery) {
            if ($recovery->run?->isFinal()) {
                $recovered += $recovery->cents();
                $taken++;
            } else {
                $scheduled += $recovery->cents();
            }
        }

        $cash = $loan->status === HrLoan::SETTLED ? GrossToNet::cents($loan->cash_settled) : 0;

        return [
            'lent' => $loan->amountCents(),
            'recovered' => $recovered,
            'scheduled' => $scheduled,
            'cash' => $cash,
            'balance' => max(0, $loan->amountCents() - $recovered - $cash),
            'instalments_taken' => $taken,
        ];
    }

    /** Whether the loan is owed by someone who has left or is leaving: to recover in the final settlement. */
    public function isLeaverBalance(HrLoan $loan): bool
    {
        return in_array($loan->status, [HrLoan::ACTIVE, HrLoan::SETTLING], true)
            && $loan->user?->employeeProfile?->left_on !== null
            && $this->balance($loan)['balance'] > 0;
    }

    /**
     * The instalments a run's line takes: for each loan being repaid by the person in the line's currency that has
     * started by the run's month end, the next instalment. Off-cycle runs take none.
     *
     * @return list<array{id: int, label: string, due: string, left_after: int}>
     */
    public function dueFor(HrPayrollRun $run, HrPayrollRunLine $line): array
    {
        if ($run->isOffCycle()) {
            return [];
        }

        $loans = HrLoan::query()
            ->where('user_id', $line->user_id)
            ->where('status', HrLoan::ACTIVE)
            ->whereDate('starts_on', '<=', $run->monthEnd()->toDateString())
            ->with('recoveries')
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get();
        $due = [];

        foreach ($loans as $loan) {
            if ($loan->currency !== $line->currency) {
                continue;
            }

            $elsewhere = $loan->recoveries->filter(fn (HrLoanRecovery $recovery): bool => $recovery->run_id !== $run->id);
            $remaining = $loan->amountCents() - $elsewhere->sum(fn (HrLoanRecovery $recovery): int => $recovery->cents());

            if ($remaining <= 0) {
                continue;
            }

            $number = $elsewhere->count() + 1;
            $amount = $loan->settle_next_run || $number >= $loan->instalments
                ? $remaining
                : min(intdiv($loan->amountCents(), max(1, $loan->instalments)), $remaining);

            $due[] = [
                'id' => $loan->id,
                'label' => $loan->kindLabel().' repayment '.min($number, $loan->instalments).' of '.$loan->instalments.($loan->settle_next_run ? ', settled in full' : ''),
                'due' => GrossToNet::money($amount),
                'left_after' => $remaining - $amount,
            ];
        }

        return $due;
    }

    /** Closes the loans the run's instalments have paid off. Called once the run is paid. */
    public function closePaidOff(HrPayrollRun $run): void
    {
        $loanIds = HrLoanRecovery::query()->where('run_id', $run->id)->pluck('loan_id');

        foreach (HrLoan::query()->whereIn('id', $loanIds)->where('status', HrLoan::ACTIVE)->get() as $loan) {
            if ($this->balance($loan)['balance'] === 0) {
                $loan->update(['status' => HrLoan::SETTLED, 'settled_at' => now()]);
                $this->audit->record('hr_loan_settled', null, 'hr_loan', $loan->id, null, ['how' => 'payroll', 'run_id' => $run->id]);
            }
        }
    }

    /** Refuses unless the actor holds Manage HR and sees the borrower's pay; returns the borrower. */
    private function authorizeLoan(HrLoan $loan, User $actor): User
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $person = $loan->user()->with('employeeProfile')->firstOrFail();
        $this->payAccess->authorizePerson($actor, $person);

        if ($person->id === $actor->id) {
            throw new LeaveDenied('Someone else in HR deals with your own loan.');
        }

        return $person;
    }
}
