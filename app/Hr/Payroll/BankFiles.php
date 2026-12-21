<?php

namespace App\Hr\Payroll;

use App\Audit\AuditLogger;
use App\Hr\LeaveDenied;
use App\Hr\Reports\EmployeeMaster;
use App\Hr\Rewards\CsvSheet;
use App\Models\HrCostCentre;
use App\Models\HrPayrollRun;
use App\Models\HrPayrollRunLine;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The files an approved run (checked, sent or locked) of a company paid from here gives to the bank and to Finance:
 *
 * - the UAE Wage Protection System salary information file (SIF): one EDR line per person paid (labour card or person
 *   id, the routing code of their bank, their IBAN, the pay period, days paid, fixed and variable income adding up to
 *   net pay, and unpaid days), then one SCR control line (employer id, the employer's bank routing code, when the file
 *   was made, the salary month, the number of EDR lines, the total and the currency, AED);
 * - a plain bank advice (name, IBAN, amount, currency, reference) for any bank;
 * - a payroll journal by company, cost centre and general ledger code (the cost centre's code, as on the Finance
 *   hand-off): earnings and employer costs as debits; deductions, employer costs payable and net pay as credits; and a
 *   carried shortfall as a debit owed by the person, so debits and credits always agree.
 *
 * A person who cannot be paid by a file (no IBAN, a missing id, nothing to pay, another currency) is left out and listed,
 * so a file is never broken. Every download is recorded in the audit log.
 */
final class BankFiles
{
    public const ADVICE_COLUMNS = ['name', 'employee_no', 'iban', 'bank', 'amount', 'currency', 'reference'];

    public const JOURNAL_COLUMNS = ['company', 'month', 'cost_centre_code', 'cost_centre_name', 'gl_code', 'account', 'currency', 'debit', 'credit'];

    public function __construct(
        private readonly PayrollRuns $runs,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Why each person of the run cannot go in the bank files, by line id. With $wps, also what the WPS file needs.
     *
     * @return array<int, array{name: string, reasons: list<string>}>
     */
    public function problems(HrPayrollRun $run, bool $wps): array
    {
        $problems = [];

        foreach ($this->lines($run) as $line) {
            $reasons = $this->reasons($line, $wps);

            if ($reasons !== []) {
                $problems[$line->id] = ['name' => (string) $line->user?->name, 'reasons' => $reasons];
            }
        }

        return $problems;
    }

    /**
     * What the company needs before a WPS file can be made.
     *
     * @return list<string>
     */
    public function companyProblems(HrPayrollRun $run): array
    {
        $run->loadMissing('company');
        $problems = [];

        if (! self::digits($run->company?->wps_employer_id, 13)) {
            $problems[] = 'The company\'s 13-digit employer id of the Ministry of Human Resources is missing.';
        }

        if (! self::digits($run->company?->wps_bank_code, 9)) {
            $problems[] = 'The 9-digit routing code of the company\'s bank is missing.';
        }

        return $problems;
    }

    /**
     * The WPS salary information file and its name.
     *
     * @return array{0: string, 1: string}
     */
    public function sif(HrPayrollRun $run, User $actor, ?CarbonImmutable $at = null): array
    {
        $this->assertReady($run, $actor);

        if (($missing = $this->companyProblems($run)) !== []) {
            throw new LeaveDenied(implode(' ', $missing).' Add it under Pay components.');
        }

        $at ??= CarbonImmutable::now();
        $paid = $this->lines($run)->filter(fn (HrPayrollRunLine $line): bool => $this->reasons($line, true) === [])->values();

        if ($paid->isEmpty()) {
            throw new LeaveDenied('Nobody in this run can be paid by a WPS file yet. See the list of people left out.');
        }

        $rows = [];
        $total = 0;
        $start = $run->monthStart();
        $end = $run->monthEnd();

        foreach ($paid as $line) {
            $result = $line->calculationResult();
            $profile = $line->user?->employeeProfile;
            $from = $profile?->joined_on !== null && $profile->joined_on->gt($start) ? $profile->joined_on : $start;
            $to = $profile?->left_on !== null && $profile->left_on->lt($end) ? $profile->left_on : $end;
            $total += GrossToNet::cents($result['net']);
            $rows[] = implode(',', [
                'EDR',
                preg_replace('/\D/', '', (string) $profile?->labour_card_no),
                $profile?->bank_routing_code,
                self::iban($line),
                $from->toDateString(),
                $to->toDateString(),
                (int) round((float) $line->days_paid),
                $result['wps_fixed'],
                $result['wps_variable'],
                (int) ceil((float) $line->unpaid_days),
            ]);
        }

        $company = $run->company;
        $rows[] = implode(',', [
            'SCR',
            $company->wps_employer_id,
            $company->wps_bank_code,
            $at->toDateString(),
            $at->format('Hi'),
            $start->format('mY'),
            count($paid),
            GrossToNet::money($total),
            'AED',
            'Salary '.$start->format('M Y').($run->isOffCycle() ? ' off-cycle '.$run->off_cycle_no : ''),
        ]);

        $this->recordDownload($run, $actor, 'wps sif', count($paid));

        return [implode("\r\n", $rows)."\r\n", $company->wps_employer_id.$at->format('ymdHis').'.SIF'];
    }

    /** The plain bank advice. */
    public function advice(HrPayrollRun $run, User $actor): string
    {
        $this->assertReady($run, $actor);

        $paid = $this->lines($run)->filter(fn (HrPayrollRunLine $line): bool => $this->reasons($line, false) === [])->values();
        $reference = 'Salary '.$run->monthStart()->format('M Y').($run->isOffCycle() ? ' off-cycle '.$run->off_cycle_no : '');
        $this->recordDownload($run, $actor, 'bank advice', $paid->count());

        return CsvSheet::write(self::ADVICE_COLUMNS, $paid->map(fn (HrPayrollRunLine $line): array => [
            $line->user?->name,
            $line->employee_no,
            self::iban($line),
            $line->user?->employeeProfile?->bank_name,
            $line->calculationResult()['net'],
            $line->currency,
            $reference,
        ])->all());
    }

    /** The payroll journal by cost centre and general ledger code. */
    public function journal(HrPayrollRun $run, User $actor): string
    {
        $this->assertReady($run, $actor);
        $run->loadMissing('company');

        $rows = [];
        $add = function (?int $centre, string $currency, string $account, bool $debit, string $amount) use (&$rows): void {
            $cents = GrossToNet::cents($amount);

            if ($cents === 0) {
                return;
            }

            $key = $centre.'|'.$currency.'|'.($debit ? 'D' : 'C').'|'.$account;
            $rows[$key] ??= ['centre' => $centre, 'currency' => $currency, 'account' => $account, 'debit' => $debit, 'cents' => 0];
            $rows[$key]['cents'] += $cents;
        };

        foreach ($this->lines($run) as $line) {
            $result = $line->calculationResult();
            $centre = $line->cost_centre_id;

            foreach ($result['earnings'] as $earning) {
                $add($centre, $line->currency, self::account($earning), true, $earning['amount']);
            }

            foreach ($result['employer'] as $cost) {
                $add($centre, $line->currency, self::account($cost), true, $cost['amount']);
                $add($centre, $line->currency, self::account($cost).' payable', false, $cost['amount']);
            }

            foreach ($result['deductions'] as $deduction) {
                $add($centre, $line->currency, self::account($deduction).' withheld', false, $deduction['amount']);
            }

            $add($centre, $line->currency, 'Shortfall owed by staff', true, $result['shortfall']);
            $add($centre, $line->currency, 'Net pay payable', false, $result['net']);
        }

        $centres = HrCostCentre::query()->whereIn('id', array_filter(array_column($rows, 'centre')))->get()->keyBy('id');
        $rows = array_values($rows);
        usort($rows, fn (array $a, array $b): int => [(string) $centres->get($a['centre'])?->code, $a['currency'], $a['debit'] ? 0 : 1, $a['account']] <=> [(string) $centres->get($b['centre'])?->code, $b['currency'], $b['debit'] ? 0 : 1, $b['account']]);

        $this->recordDownload($run, $actor, 'payroll journal', count($rows));
        $period = $run->monthStart()->format('Y-m');

        return CsvSheet::write(self::JOURNAL_COLUMNS, array_map(fn (array $row): array => [
            $run->company?->name,
            $period,
            $centres->get($row['centre'])?->code ?? '',
            $centres->get($row['centre'])?->name ?? 'No cost centre',
            $centres->get($row['centre'])?->gl_code ?? '',
            $row['account'],
            $row['currency'],
            $row['debit'] ? GrossToNet::money($row['cents']) : '',
            $row['debit'] ? '' : GrossToNet::money($row['cents']),
        ], $rows));
    }

    /** Whether an IBAN is well formed and its check digits agree (ISO 13616, modulo 97). */
    public static function validIban(?string $iban): bool
    {
        $iban = strtoupper(preg_replace('/\s+/', '', (string) $iban));

        if (preg_match('/\A[A-Z]{2}\d{2}[A-Z0-9]{11,30}\z/', $iban) !== 1 || (str_starts_with($iban, 'AE') && strlen($iban) !== 23)) {
            return false;
        }

        $digits = '';

        foreach (str_split(substr($iban, 4).substr($iban, 0, 4)) as $character) {
            $digits .= ctype_digit($character) ? $character : (string) (ord($character) - 55);
        }

        $remainder = 0;

        foreach (str_split($digits, 7) as $chunk) {
            $remainder = (int) (($remainder.$chunk) % 97);
        }

        return $remainder === 1;
    }

    /** The person's IBAN: the IBAN on their file, else the account number when it is an IBAN. */
    public static function iban(HrPayrollRunLine $line): ?string
    {
        $profile = $line->user?->employeeProfile;

        foreach ([$profile?->iban, $profile?->bank_account] as $candidate) {
            if (self::validIban($candidate)) {
                return strtoupper(preg_replace('/\s+/', '', (string) $candidate));
            }
        }

        return null;
    }

    /**
     * @return Collection<int, HrPayrollRunLine>
     */
    private function lines(HrPayrollRun $run): Collection
    {
        return $run->lines()->with('user.employeeProfile')->get()
            ->sortBy(fn (HrPayrollRunLine $line): string => mb_strtolower((string) $line->user?->name))->values();
    }

    /** @return list<string> */
    private function reasons(HrPayrollRunLine $line, bool $wps): array
    {
        $result = $line->calculationResult();

        if ($result === null) {
            return ['Pay is not worked out for this line. Gather the run again.'];
        }

        if (GrossToNet::cents($result['net']) <= 0) {
            return ['Nothing to pay this month.'];
        }

        $reasons = [];
        $profile = $line->user?->employeeProfile;

        if (self::iban($line) === null) {
            $reasons[] = 'No valid IBAN on the staff file.';
        }

        if ($wps) {
            if ($line->currency !== 'AED') {
                $reasons[] = 'Paid in '.$line->currency.'; a WPS file pays in AED.';
            }

            if (! self::digits(preg_replace('/\D/', '', (string) $profile?->labour_card_no), 14)) {
                $reasons[] = 'No 14-digit labour card or person id on the staff file.';
            }

            if (! self::digits($profile?->bank_routing_code, 9)) {
                $reasons[] = 'No 9-digit bank routing code on the staff file.';
            }
        }

        return $reasons;
    }

    private function assertReady(HrPayrollRun $run, User $actor): void
    {
        $this->runs->authorizeRun($run, $actor);

        if (! PayrollEngine::isOn($run)) {
            throw new LeaveDenied('This company is paid by an outside provider, so there are no bank files here.');
        }

        if (! $run->isApproved()) {
            throw new LeaveDenied('Bank files are made once a second person has checked the run.');
        }
    }

    private function recordDownload(HrPayrollRun $run, User $actor, string $scope, int $rows): void
    {
        $this->audit->record(EmployeeMaster::EXPORTED, $actor, 'hr_payroll_run', $run->id, null, null, [
            'scope' => $scope,
            'company_id' => $run->company_id,
            'period' => $run->monthStart()->format('Y-m'),
            'status' => $run->status,
            'rows' => $rows,
            'format' => $scope === 'wps sif' ? 'sif' : 'csv',
            'shown' => ['pay', 'bank'],
        ]);
    }

    /** @param  array{code: string, label: string}  $line */
    private static function account(array $line): string
    {
        return match ($line['code']) {
            'LOAN' => 'Loan and advance repayments',
            'SHORTFALL' => 'Shortfall recovered',
            'ONE_OFF' => 'One-off lines',
            default => preg_replace('/ \(.*\)\z/', '', $line['label']) ?: $line['code'],
        };
    }

    private static function digits(?string $value, int $length): bool
    {
        return $value !== null && preg_match('/\A\d{'.$length.'}\z/', $value) === 1;
    }
}
