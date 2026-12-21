<?php

namespace App\Hr\Travel;

use App\Audit\AuditLogger;
use App\Branding\Branding;
use App\Documents\DocumentStore;
use App\Hr\Approvals\ManagerStep;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Org\Organisation;
use App\Hr\Org\Pay;
use App\Models\HrExpenseClaim;
use App\Models\HrExpenseLine;
use App\Models\HrTravelRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Expense claims. A person writes a claim for a completed trip, or on its own, line by line with receipts, and submits
 * it within 7 days of the trip's end (or of the first expense); later only with a reason, and flagged. Their manager
 * approves it, then HR, who takes off any cash advance and says how it is paid: with a month's salary, or directly on a date.
 *
 * A claim is worked out in the currency of the person's company. Every other currency converts by itself at the UAE
 * Central Bank's official rate, as on a quotation; the rates are fixed when the claim is submitted, and HR may correct
 * one before paying.
 *
 * While the manager is away their delegate approves at the manager step, and so does the person a claim was escalated
 * to (App\Hr\Approvals\ManagerStep); they open that claim and its receipts while it waits for them, nothing more.
 * Approving for payment stays with HR and is never passed on.
 *
 * Payroll reads approvedForPayroll() through the container: app(ExpenseClaims::class)->approvedForPayroll(...).
 */
final class ExpenseClaims
{
    /** Calendar days after the trip, or the expense, a claim is due. */
    public const DUE_DAYS = 7;

    public const RECEIPT_CATEGORY = 'hr_expense_receipt';

    /** How many supporting documents are sent at once. */
    public const MAX_FILES = 5;

    /** A trip has at most one claim in these statuses at a time. */
    public const OPEN_STATUSES = [HrExpenseClaim::DRAFT, HrExpenseClaim::WAITING_MANAGER, HrExpenseClaim::WAITING_HR];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly Pay $pay,
        private readonly DocumentStore $store,
        private readonly TravelPolicy $policy,
        private readonly TravelNotices $notices,
        private readonly Organisation $organisation,
        private readonly ExchangeRates $officialRates,
        private readonly ManagerStep $managerStep,
    ) {}

    /**
     * Opens a claim for the person: for one of their completed trips, or on its own. When the input holds an amount,
     * it is the claim's first expense, with its supporting documents.
     *
     * @param  array<string, mixed>  $input  title, trip, and the fields addLine() takes.
     * @param  list<UploadedFile>  $documents
     */
    public function open(User $person, array $input, array $documents = []): HrExpenseClaim
    {
        return DB::transaction(function () use ($person, $input, $documents): HrExpenseClaim {
            $trip = null;

            if (! empty($input['trip'])) {
                $trip = HrTravelRequest::query()->whereKey((int) $input['trip'])->where('user_id', $person->id)->lockForUpdate()->first();

                if ($trip === null || $trip->status !== HrTravelRequest::COMPLETED) {
                    throw new LeaveDenied('Expenses are claimed against one of your own completed trips.');
                }

                $hasOpenClaim = HrExpenseClaim::query()->where('hr_travel_request_id', $trip->id)
                    ->whereIn('status', self::OPEN_STATUSES)->exists();

                if ($hasOpenClaim) {
                    throw new LeaveDenied('This trip already has a claim in progress. Add your expenses to it, or wait until it is decided.');
                }
            }

            $title = trim((string) ($input['title'] ?? ''));

            if ($title === '' && $trip === null) {
                throw new LeaveDenied('Say what the claim is for.');
            }

            $claim = HrExpenseClaim::query()->create([
                'user_id' => $person->id,
                'hr_travel_request_id' => $trip?->id,
                'title' => $title !== '' ? $title : 'Trip to '.$trip->city.': '.$trip->purpose,
                'status' => HrExpenseClaim::DRAFT,
            ]);

            $this->audit->record('hr_expense_claim_opened', $person, 'hr_expense_claim', $claim->id, null, ['user_id' => $person->id, 'trip_id' => $trip?->id]);

            if (($input['amount'] ?? null) !== null) {
                $this->addLine($claim, $input, $documents, $person);
            }

            return $claim;
        });
    }

    /**
     * Adds a line to a draft claim, with its invoices and receipts (PDF, JPG or PNG) kept in the private document store.
     *
     * @param  array{spent_on: string, category: string, description?: string|null, amount: mixed, currency?: string|null}  $input
     * @param  list<UploadedFile>  $documents
     */
    public function addLine(HrExpenseClaim $claim, array $input, array $documents, User $actor): HrExpenseLine
    {
        $this->assertDraftOwner($claim, $actor);

        return DB::transaction(function () use ($claim, $input, $documents, $actor): HrExpenseLine {
            $line = $claim->lines()->create([
                'spent_on' => $input['spent_on'],
                'category' => $input['category'],
                'description' => ($input['description'] ?? '') === '' ? null : $input['description'],
                'amount' => number_format((float) $input['amount'], 2, '.', ''),
                'currency' => strtoupper((string) (($input['currency'] ?? null) ?: TravelPolicy::CURRENCY)),
            ]);

            $this->keepDocuments($line, $documents, $actor);

            $this->audit->record('hr_expense_line_added', $actor, 'hr_expense_claim', $claim->id, null, ['line_id' => $line->id, 'category' => $line->category]);

            return $line;
        });
    }

    /**
     * Adds supporting documents to an expense already on a claim. The person may do it until the claim is decided, so
     * an invoice a reviewer asks for can still be sent.
     *
     * @param  list<UploadedFile>  $documents
     */
    public function addDocuments(HrExpenseLine $line, array $documents, User $actor): void
    {
        if ($line->claim->user_id !== $actor->id) {
            throw new LeaveDenied('Only the person whose claim it is adds documents to it.');
        }

        DB::transaction(function () use ($line, $documents, $actor): void {
            $claim = HrExpenseClaim::query()->whereKey($line->hr_expense_claim_id)->lockForUpdate()->firstOrFail();

            if (! in_array($claim->status, self::OPEN_STATUSES, true)) {
                throw new LeaveDenied('This claim is already decided, so nothing can be added to it.');
            }

            $this->keepDocuments($line, $documents, $actor);
            $this->audit->record('hr_expense_documents_added', $actor, 'hr_expense_claim', $claim->id, null, ['line_id' => $line->id, 'files' => count($documents), 'status' => $claim->status]);
        });
    }

    /** @param  list<UploadedFile>  $documents */
    private function keepDocuments(HrExpenseLine $line, array $documents, User $actor): void
    {
        foreach ($documents as $file) {
            $stored = $this->store->storeUpload($file, self::RECEIPT_CATEGORY, $line, $actor);

            if ($line->receipt_document_id === null) {
                $line->update(['receipt_document_id' => $stored->id]);
            }
        }
    }

    public function removeLine(HrExpenseLine $line, User $actor): void
    {
        $this->assertDraftOwner($line->claim, $actor);

        $line->delete();
        $this->audit->record('hr_expense_line_removed', $actor, 'hr_expense_claim', $line->hr_expense_claim_id, null, ['line_id' => $line->id]);
    }

    /** The last day the claim is on time: 7 days after the trip ends, or after the first expense of a claim on its own. */
    public function deadline(HrExpenseClaim $claim): ?CarbonImmutable
    {
        if ($claim->trip !== null) {
            return $claim->trip->ends_on->addDays(self::DUE_DAYS);
        }

        $first = $claim->lines->min(fn (HrExpenseLine $line): string => $line->spent_on->toDateString());

        return $first === null ? null : CarbonImmutable::parse($first)->addDays(self::DUE_DAYS);
    }

    /**
     * Sends a draft for approval. A trip's claim needs the trip report. After the deadline it goes only with a reason,
     * and is flagged.
     *
     * @param  array{trip_report?: string|null, late_reason?: string|null}  $input
     */
    public function submit(HrExpenseClaim $claim, array $input, User $actor): HrExpenseClaim
    {
        $this->assertDraftOwner($claim, $actor);
        $claim->loadMissing('lines', 'trip', 'user.reportsTo', 'user.employeeProfile');

        if ($claim->lines->isEmpty()) {
            throw new LeaveDenied('Add at least one expense before submitting the claim.');
        }

        $report = trim((string) ($input['trip_report'] ?? ''));

        if ($claim->trip !== null && $report === '') {
            throw new LeaveDenied('Write a short trip report: a trip claim is not closed without one.');
        }

        $deadline = $this->deadline($claim);
        $late = $deadline !== null && LeaveDesk::today()->greaterThan($deadline);
        $lateReason = trim((string) ($input['late_reason'] ?? ''));

        if ($late && $lateReason === '') {
            throw new LeaveDenied('Claims are submitted within '.self::DUE_DAYS.' days. This one was due by '.$deadline->format('j M Y').': say why it is late.');
        }

        $manager = $claim->user?->reportsTo;
        $hasManager = $manager !== null && $manager->is_active && $manager->id !== $claim->user_id;

        $currency = $this->currencyOf($claim);
        $rates = $this->ratesFor($claim, $currency);

        $claim->update([
            'pay_currency' => $currency,
            'rates' => $rates === [] ? null : $rates,
            'rates_source' => $rates === [] ? null : $this->officialRates->label(),
            'status' => $hasManager ? HrExpenseClaim::WAITING_MANAGER : HrExpenseClaim::WAITING_HR,
            'trip_report' => $report === '' ? null : $report,
            'is_late' => $late,
            'late_reason' => $late ? $lateReason : null,
            'submitted_at' => now(),
        ]);

        $this->audit->record('hr_expense_claim_submitted', $actor, 'hr_expense_claim', $claim->id, null, ['is_late' => $late]);
        $this->notices->claimWaiting($claim, $hasManager ? $this->managerStep->withDelegates(collect([$manager]), $claim->user) : $this->hrFor($claim));

        return $claim;
    }

    /**
     * The person, their manager and HR open a claim and its receipts; a manager's delegate, or the person it was
     * escalated to, only while it waits for them.
     */
    public function canView(User $actor, HrExpenseClaim $claim): bool
    {
        return $claim->user !== null && ($this->access->canReadPrivate($actor, $claim->user) || $this->canApproveAsManager($actor, $claim));
    }

    public function canApproveAsManager(User $actor, HrExpenseClaim $claim): bool
    {
        return $claim->status === HrExpenseClaim::WAITING_MANAGER && $claim->user_id !== $actor->id && $claim->user !== null
            && ($this->managerStep->actsAsManager($actor, $claim->user, ManagerStep::CLAIM, $claim->id) || $this->access->managesPerson($actor, $claim->user));
    }

    /** Whether approving now would be HR standing in for the person's manager, so someone else must approve the payment. */
    public function standsInForManager(User $actor, HrExpenseClaim $claim): bool
    {
        return $this->canApproveAsManager($actor, $claim) && $claim->user?->reports_to_id !== $actor->id && $this->access->manages($actor);
    }

    /** Whether the claim waits for HR after this person approved it as the manager, so it is not theirs to approve again. */
    public function approvedAsManagerBy(User $actor, HrExpenseClaim $claim): bool
    {
        return $claim->status === HrExpenseClaim::WAITING_HR && $claim->manager_approved_by === $actor->id;
    }

    /** The person's HR approves for payment; never the one who approved the claim as the manager, even when standing in for one. */
    public function canSettle(User $actor, HrExpenseClaim $claim): bool
    {
        return $claim->status === HrExpenseClaim::WAITING_HR && $claim->user_id !== $actor->id
            && $claim->manager_approved_by !== $actor->id && $claim->user !== null && $this->access->managesPerson($actor, $claim->user);
    }

    public function approveAsManager(HrExpenseClaim $claim, User $actor): HrExpenseClaim
    {
        $this->assertNotOwn($claim, $actor);

        if (! $this->canApproveAsManager($actor, $claim)) {
            throw new LeaveDenied('This claim is not waiting for you.');
        }

        $this->recordStandIn($claim, $actor);
        $claim->update(['status' => HrExpenseClaim::WAITING_HR, 'manager_approved_by' => $actor->id, 'manager_approved_at' => now()]);
        $this->audit->record('hr_expense_claim_approved', $actor, 'hr_expense_claim', $claim->id, null, ['step' => 'manager']);
        $this->notices->claimWaiting($claim, $this->hrFor($claim)->where('id', '!=', $actor->id)->values());

        return $claim;
    }

    public function decline(HrExpenseClaim $claim, string $note, User $actor): HrExpenseClaim
    {
        $this->assertNotOwn($claim, $actor);

        if (! $this->canApproveAsManager($actor, $claim) && ! $this->canSettle($actor, $claim)) {
            throw new LeaveDenied('This claim is not waiting for you.');
        }

        if ($claim->status === HrExpenseClaim::WAITING_MANAGER) {
            $this->recordStandIn($claim, $actor);
        }

        $claim->update(['status' => HrExpenseClaim::DECLINED, 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $note]);
        $this->audit->record('hr_expense_claim_declined', $actor, 'hr_expense_claim', $claim->id, null, ['user_id' => $claim->user_id]);
        $this->notices->claimDecided($claim, $actor, 'Your expense claim was declined', $note);

        return $claim;
    }

    /** The person's pay currency: of their pay in force on the date (today when none is given), else USD. */
    public function payCurrency(User $person, ?CarbonInterface $asAt = null): string
    {
        return strtoupper($this->pay->current($person, $asAt)?->currency ?: TravelPolicy::CURRENCY);
    }

    /** The local currency of the person's company. Without a company on file: their pay currency. */
    public function localCurrency(User $person): string
    {
        return strtoupper($this->organisation->companyOf($person)?->currency ?: $this->payCurrency($person));
    }

    /** The currency a claim is worked out in: fixed once it is submitted. */
    public function currencyOf(HrExpenseClaim $claim): string
    {
        return $claim->pay_currency ?? ($claim->user === null ? TravelPolicy::CURRENCY : $this->localCurrency($claim->user));
    }

    /**
     * The currencies an expense can be entered in, the local one first, then those the exchange rate source offers.
     *
     * @return list<string>
     */
    public static function currencies(string $local): array
    {
        return array_values(array_unique([$local, ...app(ExchangeRates::class)->currencies()]));
    }

    /**
     * What a form needs to convert an amount as it is typed.
     *
     * @return array{local: string, rates: array<string, float|null>, source: string}
     */
    public function conversion(string $local): array
    {
        $rates = [];

        foreach (self::currencies($local) as $currency) {
            $rates[$currency] = $this->officialRates->rate($currency, $local);
        }

        return ['local' => $local, 'rates' => $rates, 'source' => $this->officialRates->label()];
    }

    /** Units of the claim's currency for one unit of another: the rate on the claim, else today's official one. */
    public function rate(HrExpenseClaim $claim, string $currency): ?float
    {
        $currency = strtoupper($currency);
        $local = $this->currencyOf($claim);
        $kept = (float) ($claim->rates[$currency] ?? 0);

        return $currency === $local ? 1.0 : ($kept > 0 ? $kept : $this->officialRates->rate($currency, $local));
    }

    /** An expense in the claim's currency, or null when there is no rate for it yet. */
    public function converted(HrExpenseClaim $claim, HrExpenseLine $line): ?float
    {
        $rate = $this->rate($claim, $line->currency);

        return $rate === null ? null : round((float) $line->amount * $rate, 2);
    }

    /** The whole claim in its currency, or null while a rate is missing. */
    public function convertedTotal(HrExpenseClaim $claim): ?float
    {
        $amounts = $claim->lines->map(fn (HrExpenseLine $line): ?float => $this->converted($claim, $line));

        return $amounts->contains(null) ? null : round((float) $amounts->sum(), 2);
    }

    /**
     * The official rates a claim needs: for its expenses and advance, for the policy in US dollars, and for the pay
     * currency when payroll pays it. A currency without an official rate is left out, for HR to enter.
     *
     * @return array<string, float>
     */
    private function ratesFor(HrExpenseClaim $claim, string $local): array
    {
        $rates = [];

        foreach ([...$this->currenciesToConvert($claim, $local), TravelPolicy::CURRENCY] as $currency) {
            $rate = $currency === $local ? null : $this->officialRates->rate($currency, $local);

            if ($rate !== null) {
                $rates[$currency] = $rate;
            }
        }

        return $rates;
    }

    /**
     * The currencies that need a rate: those of the lines and of the advance that are not the claim's own, and the
     * person's pay currency when it is another one, so payroll can pay the claim.
     *
     * @return list<string>
     */
    public function currenciesToConvert(HrExpenseClaim $claim, string $payCurrency): array
    {
        $currencies = $claim->lines->pluck('currency')->all();

        if ($this->advance($claim) > 0) {
            $currencies[] = $claim->trip->advance_currency;
        }

        if ($claim->user !== null) {
            $currencies[] = $this->payCurrency($claim->user);
        }

        return array_values(array_diff(array_unique(array_map('strtoupper', $currencies)), [$payCurrency]));
    }

    /** The cash advance paid for the claim's trip, in the advance's own currency. */
    public function advance(HrExpenseClaim $claim): float
    {
        $trip = $claim->trip;

        return $trip === null ? 0.0 : (float) ($trip->advance_paid ?? 0);
    }

    /**
     * HR approves the claim: fixes its amount at the claim's rates or the ones HR corrected, takes off the trip's advance and
     * says how it is paid.
     *
     * @param  array<string, mixed>  $rates  Units of the claim's currency for one unit of another, where HR enters or corrects one.
     * @param  array{method: string, payment_month?: string|null, paid_on?: string|null}  $payment
     */
    public function settle(HrExpenseClaim $claim, array $rates, array $payment, User $actor): HrExpenseClaim
    {
        $this->assertNotOwn($claim, $actor);

        if ($claim->manager_approved_by === $actor->id) {
            throw new LeaveDenied('You approved this claim as the manager. Someone else in HR approves it for payment.');
        }

        if (! $this->canSettle($actor, $claim)) {
            throw new LeaveDenied($this->access->manages($actor) ? 'This claim is not waiting for HR.' : 'Only HR approves a claim for payment.');
        }

        return DB::transaction(fn (): HrExpenseClaim => $this->recordSettlement($claim, $rates, $payment, $actor));
    }

    /**
     * @param  array<string, mixed>  $rates
     * @param  array{method: string, payment_month?: string|null, paid_on?: string|null}  $payment
     */
    private function recordSettlement(HrExpenseClaim $claim, array $rates, array $payment, User $actor): HrExpenseClaim
    {
        $claim->loadMissing('lines', 'user');

        if ($claim->hr_travel_request_id !== null) {
            // Locks the trip so two claims on it are not settled at once against the same advance.
            $claim->setRelation('trip', HrTravelRequest::query()->whereKey($claim->hr_travel_request_id)->lockForUpdate()->first());
        } else {
            $claim->setRelation('trip', null);
        }

        $payCurrency = $this->currencyOf($claim);
        $method = $payment['method'];
        $month = $method === HrExpenseClaim::PAID_WITH_SALARY ? CarbonImmutable::parse(($payment['payment_month'] ?? '').'-01')->startOfMonth() : null;
        $paidOn = $method === HrExpenseClaim::PAID_DIRECTLY ? CarbonImmutable::parse((string) ($payment['paid_on'] ?? '')) : null;
        $needed = $this->currenciesToConvert($claim, $payCurrency);

        if ($month !== null) {
            // Payroll pays in the pay in force at the end of that month, and converts back with this rate.
            $needed = array_values(array_diff(array_unique([...$needed, $this->payCurrency($claim->user, $month->endOfMonth()->startOfDay())]), [$payCurrency]));
        }

        $kept = [];
        $entered = false;

        foreach ($needed as $currency) {
            $given = (float) ($rates[$currency] ?? 0);
            $known = (float) ($this->rate($claim, $currency) ?? 0);
            $rate = $given > 0 ? $given : $known;
            $entered = $entered || abs($rate - $known) > 1e-9;

            if ($rate <= 0) {
                throw new LeaveDenied('Enter the exchange rate from '.$currency.' to '.$payCurrency.'.');
            }

            $kept[$currency] = $rate;
        }

        $convert = fn (float $amount, string $currency): float => round($amount * ($currency === $payCurrency ? 1.0 : $kept[$currency]), 2);
        $total = round($claim->lines->sum(fn (HrExpenseLine $line): float => $convert((float) $line->amount, $line->currency)), 2);
        $advance = $this->advance($claim) > 0
            ? max(0.0, round($convert($this->advance($claim), $claim->trip->advance_currency) - $this->advanceAlreadyDeducted($claim, $payCurrency), 2))
            : 0.0;

        $claim->update([
            'status' => HrExpenseClaim::APPROVED,
            'pay_currency' => $payCurrency,
            'rates' => $kept === [] ? null : $kept,
            'rates_source' => $kept === [] ? null : ($entered ? 'Entered by HR' : ($claim->rates_source ?? $this->officialRates->label())),
            'total' => number_format($total, 2, '.', ''),
            'advance_deducted' => number_format($advance, 2, '.', ''),
            'payable' => number_format(round($total - $advance, 2), 2, '.', ''),
            'payment_method' => $method,
            'payment_month' => $month?->toDateString(),
            'paid_on' => $paidOn?->toDateString(),
            'decided_by' => $actor->id,
            'decided_at' => now(),
        ]);

        $this->audit->record('hr_expense_claim_settled', $actor, 'hr_expense_claim', $claim->id, null, [
            'user_id' => $claim->user_id, 'payment_method' => $method, 'payment_month' => $month?->format('Y-m'), 'paid_on' => $paidOn?->toDateString(),
        ]);
        $this->notices->claimDecided($claim, $actor, 'Your expense claim is approved', (string) $claim->paymentLabel().'.');

        return $claim;
    }

    /**
     * For payroll: the total of the person's claims approved to be paid with the salary of that month, in their pay
     * currency (of the pay in force at the end of the month). Each claim was converted to the pay currency at HR's
     * rates when approved; a claim approved under an earlier pay currency is converted back with the rate on the claim
     * when it has one. The cash advance is already taken off, so a claim whose advance was larger than its expenses
     * counts as a negative amount: money recovered from the salary.
     */
    public function approvedForPayroll(User $person, int $year, int $month): float
    {
        $first = CarbonImmutable::create($year, $month, 1);
        $currency = $this->payCurrency($person, $first->endOfMonth()->startOfDay());

        return round(HrExpenseClaim::query()
            ->where('user_id', $person->id)
            ->where('status', HrExpenseClaim::APPROVED)
            ->where('payment_method', HrExpenseClaim::PAID_WITH_SALARY)
            ->whereDate('payment_month', $first->toDateString())
            ->get()
            ->sum(function (HrExpenseClaim $claim) use ($currency): float {
                $amount = (float) $claim->payable;
                $rate = (float) ($claim->rates[$currency] ?? 0);

                return $claim->pay_currency === $currency || $rate <= 0 ? $amount : $amount / $rate;
            }), 2);
    }

    /**
     * What the claim adds up to per currency, before conversion.
     *
     * @return array<string, float>
     */
    public function totalsByCurrency(HrExpenseClaim $claim): array
    {
        return $claim->lines->groupBy('currency')
            ->map(fn (Collection $lines): float => round($lines->sum(fn (HrExpenseLine $line): float => (float) $line->amount), 2))
            ->all();
    }

    /**
     * What a reviewer should look at: lateness, meals above the per diem, hotels above the cap, missing receipts.
     *
     * @return list<array{kind: string, text: string}>
     */
    public function checks(HrExpenseClaim $claim): array
    {
        $checks = [];

        if ($claim->is_late) {
            $checks[] = ['kind' => 'late', 'text' => 'Submitted after the '.self::DUE_DAYS.'-day limit. Reason: '.$claim->late_reason];
        }

        if ($claim->trip !== null) {
            $entitlement = $this->policy->entitlement($claim->trip);
            $checks = [...$checks, ...$this->againstCap($claim, 'meals', $entitlement['per_diem_total'], 'Meals and per diem', 'the per diem of $'.number_format((float) $entitlement['per_diem_rate'], 2).' × '.$entitlement['days'].' days')];
            $checks = [...$checks, ...$this->againstCap($claim, 'hotel', $entitlement['hotel_total'], 'Hotel stays', 'the cap of $'.number_format((float) $entitlement['hotel_cap'], 2).' × '.$entitlement['nights'].' nights')];
        }

        $missing = $claim->lines->filter(fn (HrExpenseLine $line): bool => $line->receipt_document_id === null && ! ($claim->isForTrip() && $line->category === 'meals'))->count();

        if ($missing > 0) {
            $checks[] = ['kind' => 'receipt', 'text' => $missing.' '.($missing === 1 ? 'expense has' : 'expenses have').' no invoice or receipt.'];
        }

        return $checks;
    }

    /** An amount in US dollars, by the claim's rates; null while a rate it needs is not entered. */
    public function toUsd(HrExpenseClaim $claim, float $amount, string $currency): ?float
    {
        if ($currency === TravelPolicy::CURRENCY) {
            return $amount;
        }

        $toLocal = $this->rate($claim, $currency);
        $dollarToLocal = $this->rate($claim, TravelPolicy::CURRENCY);

        return $toLocal === null || $dollarToLocal === null ? null : round($amount * $toLocal / $dollarToLocal, 2);
    }

    /** A blank claim form to fill in by hand when the page cannot be used. */
    public function blankFormPdf(): string
    {
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(view('hr.travel.claim-form', [
            'categories' => array_unique([...array_values(HrExpenseLine::TRIP_CATEGORIES), ...array_values(HrExpenseLine::OTHER_CATEGORIES)]),
            'dueDays' => self::DUE_DAYS,
            'address' => app(Branding::class)->organisationAddress(),
        ])->render());
        $dompdf->setPaper('A4');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /**
     * Lines of one category against a cap in US dollars.
     *
     * @return list<array{kind: string, text: string}>
     */
    private function againstCap(HrExpenseClaim $claim, string $category, ?float $cap, string $label, string $capText): array
    {
        $lines = $claim->lines->where('category', $category);

        if ($lines->isEmpty() || $cap === null) {
            return [];
        }

        $usd = $lines->map(fn (HrExpenseLine $line): ?float => $this->toUsd($claim, (float) $line->amount, $line->currency));

        if ($usd->contains(null)) {
            return [['kind' => $category, 'text' => $label.' in another currency is checked against the policy once HR enters the exchange rate.']];
        }

        $sum = round((float) $usd->sum(), 2);

        return $sum > $cap
            ? [['kind' => $category, 'text' => $label.' come to $'.number_format($sum, 2).', above '.$capText.' = $'.number_format($cap, 2).'.']]
            : [];
    }

    /**
     * What other approved claims on the same trip already took off for its advance, in the given pay currency. A claim
     * approved under another pay currency is converted with the rate on that claim when it has one.
     */
    private function advanceAlreadyDeducted(HrExpenseClaim $claim, string $payCurrency): float
    {
        return round(HrExpenseClaim::query()
            ->where('hr_travel_request_id', $claim->hr_travel_request_id)
            ->whereKeyNot($claim->id)
            ->where('status', HrExpenseClaim::APPROVED)
            ->get()
            ->sum(function (HrExpenseClaim $other) use ($payCurrency): float {
                $amount = (float) $other->advance_deducted;
                $rate = (float) ($other->rates[$payCurrency] ?? 0);

                return $other->pay_currency === $payCurrency || $rate <= 0 ? $amount : $amount / $rate;
            }), 2);
    }

    /** Records that the actor decides at the manager step in the manager's place (as their delegate, or after an escalation). */
    private function recordStandIn(HrExpenseClaim $claim, User $actor): void
    {
        $person = $claim->user;
        $via = $person === null || $person->reports_to_id === $actor->id ? null : $this->managerStep->standIn($actor, $person, ManagerStep::CLAIM, $claim->id);

        if ($via !== null) {
            $this->managerStep->record(ManagerStep::CLAIM, $claim->id, $actor, $via, $person->reports_to_id);
            $this->audit->record('hr_expense_claim_stand_in', $actor, 'hr_expense_claim', $claim->id, null, ['via' => $via, 'on_behalf_of' => $person->reports_to_id]);
        }
    }

    /** @return Collection<int, User> */
    private function hrFor(HrExpenseClaim $claim): Collection
    {
        return $this->access->hrPeople(about: $claim->user)->where('id', '!=', $claim->user_id)->values();
    }

    private function assertDraftOwner(HrExpenseClaim $claim, User $actor): void
    {
        if ($claim->user_id !== $actor->id) {
            throw new LeaveDenied('Only the person claiming changes or submits their claim.');
        }

        if ($claim->status !== HrExpenseClaim::DRAFT) {
            throw new LeaveDenied('This claim was already submitted.');
        }
    }

    private function assertNotOwn(HrExpenseClaim $claim, User $actor): void
    {
        if ($claim->user_id === $actor->id) {
            throw new LeaveDenied('Nobody approves their own expense claim.');
        }
    }
}
