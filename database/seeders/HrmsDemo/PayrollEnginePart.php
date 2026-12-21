<?php

namespace Database\Seeders\HrmsDemo;

use App\Hr\Payroll\Loans;
use App\Hr\Payroll\PayComponents;
use App\Hr\Payroll\PayrollRuns;
use App\Hr\Payroll\PayStructures;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrPayrollRun;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The payroll engine at the head office (Meridian Group Holdings): its payroll is worked out here, with the default
 * components, a phone allowance and a 5% employer pension; pay structures for its managers; bank details for everyone;
 * a loan to one person; and last month's run prepared by group HR, checked by the UAE HR manager and paid, so its
 * payslips are released (the group HR director sees their own).
 */
final class PayrollEnginePart
{
    /** @var list<string> */
    public array $skipped = [];

    public function __construct(private readonly Demo $demo) {}

    public function run(): void
    {
        $demo = $this->demo;
        $company = HrCompany::query()->findOrFail($demo->codes['HOLD']);
        $chief = $demo->persona('chief');
        $checker = $demo->persona('country');
        $components = app(PayComponents::class);

        $this->attempt('Payroll engine settings', function () use ($components, $company, $chief): void {
            $components->saveSettings($company, ['payroll_engine' => true, 'wps_employer_id' => '1000000000017', 'wps_bank_code' => '600310101'], $chief);
            $components->save($company, null, ['code' => 'PHONE', 'name' => 'Phone allowance', 'kind' => 'earning', 'method' => 'fixed', 'recurrence' => 'recurring', 'wps_part' => 'variable', 'sort_order' => 50, 'is_active' => true], $chief);
            $pension = $components->forCompany($company)->firstWhere('code', 'ER_PENSION');
            $components->save($company, $pension, ['name' => 'Employer pension', 'kind' => 'employer', 'method' => 'pct_basic', 'rate' => 5, 'recurrence' => 'recurring', 'wps_part' => 'fixed', 'sort_order' => 210, 'is_active' => true], $chief);
        });

        $people = array_filter($demo->active([$company->id]), fn (array $person): bool => $person['type'] !== 'consultant');
        $this->bankDetails(array_keys($people));
        $month = $demo->today->startOfMonth()->subMonthNoOverflow();
        $structures = app(PayStructures::class);

        foreach ($people as $id => $person) {
            if (! in_array($person['level'], ['head', 'exec', 'ceo'], true) || $id === $demo->personas['chief']) {
                continue;
            }

            $this->attempt('Pay structure '.$id, fn () => $structures->record(User::query()->with('employeeProfile')->findOrFail($id), [
                'effective_on' => $month->subMonthsNoOverflow(6)->toDateString(), 'currency' => $company->currency,
                'amounts' => ['PHONE' => 150], 'reason' => 'Phone allowance for managers',
            ], $chief));
        }

        $borrower = collect($people)->first(fn (array $person, int $id): bool => $person['level'] === 'staff');

        if ($borrower !== null) {
            $this->attempt('Loan', function () use ($borrower, $chief, $checker, $month): void {
                $loans = app(Loans::class);
                $loan = $loans->record(User::query()->with('employeeProfile.company')->findOrFail($borrower['id']), [
                    'kind' => 'loan', 'amount' => 1500, 'instalments' => 6, 'starts_on' => $month->format('Y-m'), 'reason' => 'Rent deposit',
                ], $chief);
                $loans->approve($loan, $checker);
            });
        }

        $this->attempt('Head office payroll '.$month->format('Y-m'), function () use ($company, $chief, $checker, $month, $demo): void {
            $runs = app(PayrollRuns::class);
            $run = $runs->open($company, $month->year, $month->month, $chief);
            $runs->check($run, $checker);
            $runs->markSent($run, 'Bank advice uploaded to the bank portal.', $chief);
            $paid = $month->endOfMonth()->subDays(3);
            DB::table('hr_payroll_runs')->where('id', $run->id)->update([
                'created_at' => $demo->at($paid->subDays(4)), 'checked_at' => $demo->at($paid->subDay(), 11),
                'sent_at' => $demo->at($paid, 15), 'payslips_released_at' => $demo->at($paid, 15), 'updated_at' => $demo->at($paid, 15),
            ]);
        });

        if (! HrPayrollRun::query()->where('company_id', $company->id)->whereNotNull('payslips_released_at')->exists()) {
            $this->skipped[] = 'No head office run with payslips.';
        }
    }

    /**
     * A bank, a valid UAE IBAN, a routing code and a labour card number for each person.
     *
     * @param  list<int>  $userIds
     */
    private function bankDetails(array $userIds): void
    {
        foreach ($userIds as $index => $userId) {
            $account = str_pad((string) (1000000 + $userId), 16, '0', STR_PAD_LEFT);
            EmployeeProfile::query()->where('user_id', $userId)->first()?->forceFill([
                'bank_name' => 'SAMPLE National Bank',
                'iban' => self::iban('033', $account),
                'bank_routing_code' => '803320101',
                'labour_card_no' => str_pad((string) (40000000 + $index), 14, '0', STR_PAD_LEFT),
            ])->save();
        }
    }

    /** A UAE IBAN with correct check digits for a bank code and account number. */
    private static function iban(string $bank, string $account): string
    {
        $digits = $bank.$account.'1014'.'00';
        $remainder = 0;

        foreach (str_split($digits, 7) as $chunk) {
            $remainder = (int) (($remainder.$chunk) % 97);
        }

        return 'AE'.str_pad((string) (98 - $remainder), 2, '0', STR_PAD_LEFT).$bank.$account;
    }

    private function attempt(string $what, callable $step): mixed
    {
        try {
            return $step();
        } catch (Throwable $failure) {
            $this->skipped[] = $what.': '.$failure::class.': '.$failure->getMessage();

            return null;
        }
    }
}
