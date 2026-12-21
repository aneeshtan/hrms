<?php

namespace App\Hr\Exits;

use App\Audit\AuditLogger;
use App\Branding\Branding;
use App\Hr\Assets\Assets;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Org\Organisation;
use App\Hr\Org\Pay;
use App\Hr\Payroll\PayAccess;
use App\Models\HrSeparation;
use App\Models\HrSettlement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * The final settlement of a separation. HR runs the calculator once the last working day is agreed: it takes the pay
 * in force on that day, the service from the joining date, the unused annual leave and the country's rule set, and
 * keeps the result as a draft HR may correct line by line. A second person finalises it; from then on it is locked
 * and its statement can be downloaded. It is not finalised while the leaver still holds company assets, unless HR
 * recorded an override with a reason (App\Hr\Assets\Assets). Every figure is an estimate to be checked against local law and the contract.
 * Amounts never go into the audit log.
 */
final class Settlements
{
    public const ESTIMATE = 'Every figure is an estimate. Check it against local law and the employment contract before anything is paid.';

    public const MAX_OTHER_LINES = 12;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly ExitRules $rules,
        private readonly SettlementCalculator $calculator,
        private readonly Organisation $organisation,
        private readonly Pay $pay,
        private readonly LeaveDesk $leave,
        private readonly PayAccess $payAccess,
        private readonly Assets $assets,
    ) {}

    /**
     * What has to be on file before the calculator can run, in words for HR. Empty when it can.
     *
     * @return list<string>
     */
    public function missing(HrSeparation $separation): array
    {
        $person = $separation->user;
        $missing = [];

        if (! $separation->isAccepted() || $separation->last_working_day === null) {
            $missing[] = 'The last working day is not agreed yet.';
        }

        if ($person?->employeeProfile?->joined_on === null) {
            $missing[] = 'No joining date is on '.($person?->name ?? 'the person').'\'s employee file, so the length of service is unknown.';
        }

        if ($person !== null && $this->pay->current($person, $separation->last_working_day ?? LeaveDesk::today()) === null) {
            $missing[] = 'No pay is recorded for '.$person->name.($separation->last_working_day ? ' on '.$separation->last_working_day->format('j M Y') : '').'. Record it on their staff file first.';
        }

        return $missing;
    }

    /**
     * Works the settlement out afresh from what is on file. Lines HR added by hand are kept; corrections to the
     * calculated lines are replaced.
     */
    public function calculate(HrSeparation $separation, User $actor): HrSettlement
    {
        $this->assertHr($actor, $separation->user_id);

        $missing = $this->missing($separation);

        if ($missing !== []) {
            throw new LeaveDenied('The settlement cannot be calculated yet. '.implode(' ', $missing));
        }

        $settlement = $separation->settlement ?? new HrSettlement(['hr_separation_id' => $separation->id, 'user_id' => $separation->user_id]);
        $this->assertDraft($settlement);

        $person = $separation->user;
        $joined = $person->employeeProfile->joined_on;
        $left = $separation->last_working_day;
        $pay = $this->pay->current($person, $left);
        $company = $this->organisation->companyOf($person);
        [$country, $rule] = $this->rules->for($company?->country);
        $basic = $pay->amount('basic');
        $gross = $pay->gross();
        $years = $this->calculator->serviceYears($joined, $left);
        $leaveDays = $this->unusedLeaveAt($person, $joined, $left);

        $lines = array_values(array_filter([
            $this->calculator->leave($rule, $basic, $gross, $leaveDays),
            $this->calculator->gratuity($rule, $basic, $gross, $years, $separation->isResignation()),
            $this->calculator->notice($rule, $gross, $separation->notice_pay_days),
        ]));
        $kept = array_values(array_filter($settlement->lineItems(), fn (array $line): bool => $line['key'] === 'other'));

        $settlement->fill([
            'status' => HrSettlement::DRAFT,
            'country' => $country,
            'currency' => strtoupper((string) ($pay->currency ?: $company?->currency ?: 'USD')),
            'joined_on' => $joined->toDateString(),
            'left_on' => $left->toDateString(),
            'service_years' => $years,
            'basic' => number_format($basic, 2, '.', ''),
            'gross' => number_format($gross, 2, '.', ''),
            'rules' => $rule,
            'prepared_by' => $actor->id,
        ]);
        $this->store($settlement, array_merge($lines, $kept));

        $this->audit->record('hr_settlement_calculated', $actor, 'hr_settlement', $settlement->id, null, [
            'user_id' => $settlement->user_id,
            'country' => $country,
            'left_on' => $settlement->left_on->toDateString(),
        ]);

        return $settlement;
    }

    /**
     * Annual leave unused on the last working day: the yearly days earned day by day from 1 January (or the joining
     * day) to the last working day, plus the year's approved adjustments (carried-forward days included), less approved
     * leave taken that year. Leave not yet earned is not paid out, whatever the yearly allowance.
     */
    private function unusedLeaveAt(User $person, CarbonInterface $joined, CarbonInterface $left): float
    {
        $year = $left->year;
        $annual = $this->leave->balance($person, $year)['annual'] ?? null;

        if ($annual === null) {
            return 0.0;
        }

        $yearStart = CarbonImmutable::create($year, 1, 1);
        $from = $joined->greaterThan($yearStart) ? $joined->toImmutable()->startOfDay() : $yearStart;
        $served = $left->lessThan($from) ? 0 : (int) $from->diffInDays($left->toImmutable()->startOfDay()) + 1;
        $earned = $this->leave->yearlyAnnualDays($person) * $served / $yearStart->daysInYear;

        return max(0.0, floor(($earned + $annual['adjusted'] - $annual['taken']) * 100) / 100);
    }

    /**
     * HR corrects the draft: the days or the amount of a calculated line, and the other earnings and deductions.
     * Changing the days of a line works its amount out again at the line's rate; otherwise a changed amount stands.
     *
     * @param  array<string, array{days?: string|float|null, amount?: string|float|null}>  $corrections  By line key.
     * @param  list<array{label?: string|null, amount?: string|float|null, direction?: string|null}>  $others
     */
    public function update(HrSettlement $settlement, array $corrections, array $others, User $actor): HrSettlement
    {
        $this->assertHr($actor, $settlement->user_id);
        $this->assertDraft($settlement);

        $lines = [];

        foreach ($settlement->lineItems() as $line) {
            if ($line['key'] === 'other') {
                continue;
            }

            $input = $corrections[$line['key']] ?? [];
            $days = is_numeric($input['days'] ?? null) ? round((float) $input['days'], 2) : null;
            $amount = is_numeric($input['amount'] ?? null) ? round((float) $input['amount'], 2) : null;

            if ($days !== null && $line['rate'] !== null && abs($days - (float) $line['days']) >= 0.005) {
                $sign = $line['amount'] < 0 ? -1 : 1;
                $line['days'] = abs($days);
                $line['amount'] = round($sign * abs($days) * (float) $line['rate'], 2);
                $line['working'] = rtrim(rtrim(number_format(abs($days), 2, '.', ''), '0'), '.').' days × '.number_format((float) $line['rate'], 2).' a day, days corrected by HR';
            } elseif ($amount !== null && abs($amount - (float) $line['amount']) >= 0.005) {
                $line['amount'] = $amount;
                $line['working'] = preg_replace('/; amount corrected by HR$/', '', $line['working']).'; amount corrected by HR';
            }

            $lines[] = $line;
        }

        foreach (array_slice($others, 0, self::MAX_OTHER_LINES) as $other) {
            $label = mb_substr(trim((string) ($other['label'] ?? '')), 0, 120);
            $amount = is_numeric($other['amount'] ?? null) ? abs(round((float) $other['amount'], 2)) : 0.0;

            if ($label === '' || $amount === 0.0) {
                continue;
            }

            $deduct = ($other['direction'] ?? 'add') === 'deduct';
            $lines[] = $this->calculator->line('other', $label, null, null, $deduct ? -$amount : $amount, $deduct ? 'Deduction entered by HR' : 'Earning entered by HR');
        }

        $settlement->prepared_by = $actor->id;
        $this->store($settlement, $lines);
        $this->audit->record('hr_settlement_edited', $actor, 'hr_settlement', $settlement->id, null, ['user_id' => $settlement->user_id, 'lines' => count($lines)]);

        return $settlement;
    }

    /** The second person: holds Manage HR, did not prepare or last change the draft, and is not the person paid. */
    public function canFinalise(User $actor, HrSettlement $settlement): bool
    {
        return ! $settlement->isFinal()
            && $this->mayWorkOn($actor, $settlement->user_id)
            && $actor->id !== $settlement->prepared_by
            && $actor->id !== $settlement->user_id;
    }

    public function finalise(HrSettlement $settlement, User $actor): HrSettlement
    {
        $this->assertDraft($settlement);

        if (! $this->access->manages($actor)) {
            throw new LeaveDenied('Only HR or an administrator finalises a settlement.');
        }

        $this->payAccess->authorizePerson($actor, User::query()->findOrFail($settlement->user_id));

        if ($actor->id === $settlement->prepared_by) {
            throw new LeaveDenied('You prepared or last changed this settlement. A second person in HR, or an administrator, finalises it.');
        }

        if ($actor->id === $settlement->user_id) {
            throw new LeaveDenied('Someone else in HR, or an administrator, finalises your own settlement.');
        }

        $separation = $settlement->separation()->first();

        if ($separation !== null) {
            $this->assets->assertCleared($separation);
        }

        $at = now();
        $settlement->update([
            'status' => HrSettlement::FINALISED,
            'finalised_by' => $actor->id,
            'finalised_at' => $at,
            'reference' => 'FS-'.$at->format('Y').'-'.str_pad((string) $settlement->id, 4, '0', STR_PAD_LEFT),
        ]);

        $this->audit->record('hr_settlement_finalised', $actor, 'hr_settlement', $settlement->id, null, [
            'user_id' => $settlement->user_id,
            'reference' => $settlement->reference,
            'prepared_by' => $settlement->prepared_by,
        ]);

        return $settlement;
    }

    /** The statement of a finalised settlement. */
    public function pdf(HrSettlement $settlement): string
    {
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(view('hr.exits.statement', [
            'settlement' => $settlement,
            'separation' => $settlement->separation,
            'lines' => $settlement->lineItems(),
            'address' => app(Branding::class)->organisationAddress(),
        ])->render());
        $dompdf->setPaper('A4');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function store(HrSettlement $settlement, array $lines): void
    {
        $totals = $this->calculator->totals($lines);

        $settlement->fill([
            'lines' => json_encode(array_values($lines), JSON_THROW_ON_ERROR),
            'total_earnings' => number_format($totals['earnings'], 2, '.', ''),
            'total_deductions' => number_format($totals['deductions'], 2, '.', ''),
            'net' => number_format($totals['net'], 2, '.', ''),
        ])->save();
    }

    private function assertDraft(HrSettlement $settlement): void
    {
        if ($settlement->isFinal()) {
            throw new LeaveDenied('This settlement is finalised and can no longer be changed.');
        }
    }

    /**
     * Whether the person works on this settlement: does HR for the person leaving and sees their pay. A settlement is
     * money, so HR without pay for the person neither sees its amounts nor changes it.
     */
    public function mayWorkOn(User $actor, int $personId): bool
    {
        $person = User::query()->with('employeeProfile')->find($personId);

        return $person !== null && $this->payAccess->coversPerson($actor, $person);
    }

    private function assertHr(User $actor, int $personId): void
    {
        if (! $this->access->manages($actor)) {
            throw new LeaveDenied('Only HR works on a final settlement.');
        }

        $this->payAccess->authorizePerson($actor, User::query()->findOrFail($personId));

        if ($personId === $actor->id) {
            throw new LeaveDenied('Someone else in HR, or an administrator, works out your own settlement.');
        }
    }
}
