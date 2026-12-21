<?php

namespace App\Http\Controllers\Hr;

use App\Documents\InvalidDocument;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Travel\ExpenseClaims;
use App\Hr\Travel\TravelPolicy;
use App\Http\Controllers\Controller;
use App\Models\HrExpenseClaim;
use App\Models\HrExpenseLine;
use App\Models\User;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Expense claims: the person writes and submits their claim line by line with receipts, their manager approves it, and
 * HR says how it is paid. A blank form is there for when the page cannot be used.
 */
class ExpenseClaimController extends Controller
{
    private const EXPENSE_MESSAGES = [
        'spent_on.before_or_equal' => 'An expense cannot be in the future.',
        'trip.required_if' => 'Choose the trip the expense was for.',
        'currency.in' => 'Choose a currency from the list.',
        'documents.required' => 'Choose the invoice or receipt to add.',
        'documents.max' => 'Choose up to '.ExpenseClaims::MAX_FILES.' files at once.',
        'documents.*.mimes' => 'An invoice or receipt is a PDF, JPG or PNG file.',
        'documents.*.max' => 'One of the files is too large.',
    ];

    private const EXPENSE_NAMES = ['spent_on' => 'date', 'documents' => 'invoices and receipts', 'documents.*' => 'invoice or receipt'];

    public function __construct(
        private readonly ExpenseClaims $claims,
        private readonly TravelPolicy $policy,
        private readonly HrAccess $access,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $forTrip = $request->input('kind', $request->filled('trip') ? 'trip' : 'other') === 'trip';
        $input = $request->validate([
            'kind' => ['nullable', Rule::in(['trip', 'other'])],
            'title' => ['nullable', 'string', 'max:160'],
            'trip' => ['nullable', 'integer', 'required_if:kind,trip'],
            ...$this->expenseRules($forTrip ? HrExpenseLine::TRIP_CATEGORIES : HrExpenseLine::OTHER_CATEGORIES, $request->user(), first: true),
        ], self::EXPENSE_MESSAGES, self::EXPENSE_NAMES);

        if (! $forTrip) {
            unset($input['trip']);
        }

        try {
            $claim = $this->claims->open($request->user(), $input, $request->file('documents', []));
        } catch (LeaveDenied|InvalidDocument $denied) {
            return redirect()->to(route('hr.travel.index').($forTrip ? '#trip-claims' : '#other-claims'))->with('hr_error', $denied->getMessage())->withInput();
        }

        return redirect()->route('hr.travel.claims.show', $claim)->with('hr_status', 'The claim is saved as a draft. Add any other expense with its documents, then submit it.');
    }

    public function show(Request $request, HrExpenseClaim $claim): View
    {
        $claim->load('user:id,name,reports_to_id', 'user.employeeProfile', 'trip.user.employeeProfile', 'lines.documents', 'managerApprover:id,name', 'decider:id,name');
        abort_unless($this->claims->canView($request->user(), $claim), 403);

        $user = $request->user();
        $currency = $this->claims->currencyOf($claim);
        $toConvert = $this->claims->currenciesToConvert($claim, $currency);

        return view('hr.travel.claim', [
            'claim' => $claim,
            'isOwner' => $claim->user_id === $user->id,
            'canApprove' => $this->claims->canApproveAsManager($user, $claim),
            'canSettle' => $this->claims->canSettle($user, $claim),
            'standsIn' => $standsIn = $this->claims->standsInForManager($user, $claim),
            'managerName' => $standsIn ? User::query()->whereKey($claim->user->reports_to_id)->value('name') : null,
            'approvedAsManagerByViewer' => $this->claims->approvedAsManagerBy($user, $claim),
            'deadline' => $this->claims->deadline($claim),
            'today' => LeaveDesk::today(),
            'checks' => $this->claims->checks($claim),
            'totals' => $this->claims->totalsByCurrency($claim),
            'currency' => $currency,
            'company' => $claim->user->employeeProfile?->company,
            'toConvert' => $toConvert,
            'rates' => collect($toConvert)->mapWithKeys(fn (string $code): array => [$code => $this->claims->rate($claim, $code)])->all(),
            'converted' => $claim->lines->mapWithKeys(fn (HrExpenseLine $line): array => [$line->id => $this->claims->converted($claim, $line)])->all(),
            'convertedTotal' => $this->claims->convertedTotal($claim),
            'conversion' => $this->claims->conversion($currency),
            'advance' => $this->claims->advance($claim),
            'entitlement' => $claim->trip === null ? null : $this->policy->entitlement($claim->trip),
            'canAddDocuments' => $claim->user_id === $user->id && in_array($claim->status, ExpenseClaims::OPEN_STATUSES, true),
            'dueDays' => ExpenseClaims::DUE_DAYS,
        ]);
    }

    public function addLine(Request $request, HrExpenseClaim $claim): RedirectResponse
    {
        abort_unless($claim->user_id === $request->user()->id, 403);

        $input = $request->validate($this->expenseRules($claim->categories(), $claim->user), self::EXPENSE_MESSAGES, self::EXPENSE_NAMES);

        return $this->attempt($claim, fn () => $this->claims->addLine($claim, $input, $request->file('documents', []), $request->user()), 'The expense is added.');
    }

    /** The person adds an invoice or receipt to an expense already on their claim, until the claim is decided. */
    public function addDocuments(Request $request, HrExpenseClaim $claim, HrExpenseLine $line): RedirectResponse
    {
        abort_unless($claim->user_id === $request->user()->id && $line->hr_expense_claim_id === $claim->id, 403);

        $rules = $this->expenseRules($claim->categories(), $claim->user);
        $request->validate(['documents' => ['required', ...array_slice($rules['documents'], 1)], 'documents.*' => $rules['documents.*']], self::EXPENSE_MESSAGES, self::EXPENSE_NAMES);
        $line->setRelation('claim', $claim);
        $files = $request->file('documents');

        return $this->attempt($claim, fn () => $this->claims->addDocuments($line, $files, $request->user()), count($files) === 1 ? 'The document is added.' : 'The documents are added.');
    }

    public function removeLine(Request $request, HrExpenseClaim $claim, HrExpenseLine $line): RedirectResponse
    {
        abort_unless($claim->user_id === $request->user()->id && $line->hr_expense_claim_id === $claim->id, 403);

        $line->setRelation('claim', $claim);

        return $this->attempt($claim, fn () => $this->claims->removeLine($line, $request->user()), 'The expense is removed.');
    }

    public function submit(Request $request, HrExpenseClaim $claim): RedirectResponse
    {
        abort_unless($claim->user_id === $request->user()->id, 403);

        $input = $request->validate([
            'trip_report' => ['nullable', 'string', 'max:3000'],
            'late_reason' => ['nullable', 'string', 'max:300'],
        ]);

        return $this->attempt($claim, fn () => $this->claims->submit($claim, $input, $request->user()), 'The claim is submitted for approval.');
    }

    public function approve(Request $request, HrExpenseClaim $claim): RedirectResponse
    {
        abort_unless($this->claims->canApproveAsManager($request->user(), $claim), 403);

        $message = $this->claims->standsInForManager($request->user(), $claim)
            ? 'Approved in place of the manager. Someone else in HR, or an administrator, approves it for payment, so it no longer waits for you.'
            : 'Approved. HR approves it for payment next.';

        return $this->attempt($claim, fn () => $this->claims->approveAsManager($claim, $request->user()), $message);
    }

    public function settle(Request $request, HrExpenseClaim $claim): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_if($claim->user_id === $request->user()->id || $claim->user === null, 403);
        $this->access->authorizePerson($request->user(), $claim->user);

        $input = $request->validate([
            'rates' => ['nullable', 'array'],
            'rates.*' => ['nullable', 'numeric', 'gt:0', 'max:1000000'],
            'method' => ['required', Rule::in([HrExpenseClaim::PAID_WITH_SALARY, HrExpenseClaim::PAID_DIRECTLY])],
            'payment_month' => ['nullable', 'required_if:method,'.HrExpenseClaim::PAID_WITH_SALARY, 'date_format:Y-m'],
            'paid_on' => ['nullable', 'required_if:method,'.HrExpenseClaim::PAID_DIRECTLY, 'date'],
        ], [
            'payment_month.required_if' => 'Choose the month whose salary pays the claim.',
            'paid_on.required_if' => 'Give the date the claim is paid.',
        ]);

        return $this->attempt($claim, fn () => $this->claims->settle($claim, array_change_key_case($input['rates'] ?? [], CASE_UPPER), $input, $request->user()), 'The claim is approved for payment and '.$claim->user?->name.' is told.');
    }

    public function decline(Request $request, HrExpenseClaim $claim): RedirectResponse
    {
        abort_unless($this->claims->canApproveAsManager($request->user(), $claim) || $this->claims->canSettle($request->user(), $claim), 403);

        $input = $request->validate(['note' => ['required', 'string', 'max:300']], ['note.required' => 'Say why the claim is declined.']);

        return $this->attempt($claim, fn () => $this->claims->decline($claim, $input['note'], $request->user()), 'The claim is declined and '.$claim->user?->name.' is told.');
    }

    /** The printable empty claim form, for when the page cannot be used. */
    public function blankForm(): Response
    {
        return response($this->claims->blankFormPdf(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="expense-claim-form.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The fields of one expense. The first one, sent while starting a claim, may be left out as a whole.
     *
     * @param  array<string, string>  $categories
     * @return array<string, list<mixed>>
     */
    private function expenseRules(array $categories, User $person, bool $first = false): array
    {
        $needed = $first ? ['nullable', 'required_with:amount,documents'] : ['required'];

        return [
            'spent_on' => [...$needed, 'date', 'before_or_equal:'.LeaveDesk::today()->toDateString()],
            'category' => [...$needed, Rule::in(array_keys($categories))],
            'description' => ['nullable', 'string', 'max:200'],
            'amount' => [...($first ? ['nullable', 'required_with:documents'] : ['required']), 'numeric', 'gt:0', 'max:1000000'],
            'currency' => [...$needed, 'string', Rule::in(ExpenseClaims::currencies($this->claims->localCurrency($person)))],
            'documents' => ['nullable', 'array', 'max:'.ExpenseClaims::MAX_FILES],
            'documents.*' => ['file', 'mimes:pdf,jpg,jpeg,png', 'max:'.(int) (config('hr.documents.max_bytes') / 1024)],
        ];
    }

    /** Runs an action and goes back to the claim, with what happened or why it was refused. */
    private function attempt(HrExpenseClaim $claim, Closure $action, string $message): RedirectResponse
    {
        try {
            $action();
        } catch (LeaveDenied|InvalidDocument $denied) {
            return redirect()->route('hr.travel.claims.show', $claim)->with('hr_error', $denied->getMessage())->withInput();
        }

        return redirect()->route('hr.travel.claims.show', $claim)->with('hr_status', $message);
    }
}
