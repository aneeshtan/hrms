@php
    use App\Models\HrExpenseClaim;

    $money = fn (float|string|null $amount): string => number_format((float) $amount, 2);
    $rateText = fn (float $rate): string => rtrim(rtrim(number_format($rate, 6, '.', ''), '0'), '.');
    $foreign = $claim->lines->contains(fn ($line): bool => $line->currency !== $currency);
@endphp
<x-layouts.app title="Expense claim">
    @include('hr.partials.nav')
    <p><a href="{{ route('hr.travel.index') }}#{{ $claim->isForTrip() ? 'trip-claims' : 'other-claims' }}">Back to Travel &amp; expenses</a></p>
    <h1>{{ $claim->isForTrip() ? 'Trip expenses' : 'Expense claim' }}: {{ $claim->title }}</h1>
    <p>
        <span class="pill {{ $claim->statusPill() }}">{{ $claim->statusLabel() }}</span>
        @if ($claim->is_late) <span class="pill pill-amber">Late</span>@endif
        <span class="muted">{{ $claim->user?->name }}@if ($claim->trip) · trip to {{ $claim->trip->city }}, {{ $claim->trip->starts_on->format('j M Y') }} to {{ $claim->trip->ends_on->format('j M Y') }}@endif</span>
    </p>
    @if ($deadline)
        <p class="muted">Due by {{ $deadline->format('j M Y') }}: {{ $dueDays }} days after {{ $claim->trip ? 'the trip ended' : 'the first expense' }}.</p>
    @endif

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    @if ($checks !== [])
        <div class="card">
            <h2>To check</h2>
            <ul>
                @foreach ($checks as $check)
                    <li><span class="pill {{ $check['kind'] === 'receipt' ? 'pill-amber' : 'pill-red' }}">{{ $check['kind'] === 'late' ? 'Late' : ($check['kind'] === 'receipt' ? 'Document missing' : 'Over the policy') }}</span> {{ $check['text'] }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($entitlement && ! $entitlement['missing'])
        <p class="muted">Entitlement for this trip: per diem ${{ $money($entitlement['per_diem_rate']) }} × {{ $entitlement['days'] }} days = ${{ $money($entitlement['per_diem_total']) }}; hotel up to ${{ $money($entitlement['hotel_cap']) }} × {{ $entitlement['nights'] }} nights = ${{ $money($entitlement['hotel_total']) }}.</p>
    @endif

    <div class="card" id="lines">
        <h2>Expenses</h2>
        @if ($claim->lines->isEmpty())
            <p class="muted">No expenses yet.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Date</th><th>Category</th><th>Description</th><th>Amount</th>@if ($foreign)<th>In {{ $currency }}</th>@endif<th>Invoices and receipts</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($claim->lines as $line)
                            <tr>
                                <td>{{ $line->spent_on->format('j M Y') }}</td>
                                <td>{{ $line->categoryLabel() }}</td>
                                <td>{{ $line->description ?? '—' }}</td>
                                <td>{{ $line->currency }} {{ $money($line->amount) }}</td>
                                @if ($foreign)<td>{{ $converted[$line->id] === null ? 'Rate needed' : $money($converted[$line->id]) }}</td>@endif
                                <td>
                                    @forelse ($line->documents as $document)
                                        <a href="{{ route('documents.view', $document) }}" target="_blank" rel="noopener">{{ $document->original_name }}</a>@if (! $loop->last)<br>@endif
                                    @empty
                                        <span class="muted">None</span>
                                    @endforelse
                                    @if ($canAddDocuments)
                                        <details class="hr-add-file">
                                            <summary>Add a document</summary>
                                            <form method="POST" action="{{ route('hr.travel.claims.lines.documents', [$claim, $line]) }}" enctype="multipart/form-data">
                                                @csrf
                                                <input type="file" name="documents[]" multiple required accept=".pdf,.jpg,.jpeg,.png" aria-label="Invoices and receipts for {{ $line->categoryLabel() }}, {{ $line->spent_on->format('j M Y') }}">
                                                <button type="submit">Upload</button>
                                            </form>
                                        </details>
                                    @endif
                                </td>
                                <td>
                                    @if ($isOwner && $claim->status === HrExpenseClaim::DRAFT)
                                        <form method="POST" action="{{ route('hr.travel.claims.lines.destroy', [$claim, $line]) }}" data-confirm="Remove this expense?">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit">Remove</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p><strong>Total: {{ $convertedTotal !== null ? $currency.' '.$money($convertedTotal) : collect($totals)->map(fn (float $sum, string $code): string => $code.' '.$money($sum))->implode(' + ') }}</strong>@if ($advance > 0), less the cash advance of {{ $claim->trip->advance_currency }} {{ $money($advance) }}@endif</p>
            @if ($foreign && $claim->status !== HrExpenseClaim::APPROVED)
                <p class="meta">
                    @foreach (array_filter($rates) as $code => $rate)1 {{ $code }} = {{ $rateText($rate) }} {{ $currency }}@if (! $loop->last), @endif @endforeach
                    ({{ $claim->rates_source ?? $conversion['source'] }}).
                    {{ $claim->status === HrExpenseClaim::DRAFT ? 'The rate is fixed when you submit the claim.' : 'Fixed when the claim was submitted.' }}
                    @if ($convertedTotal === null) HR enters the rate that is missing.@endif
                </p>
            @endif
        @endif

        @if ($claim->status === HrExpenseClaim::APPROVED)
            <p><strong>Approved: {{ $claim->pay_currency }} {{ $money($claim->total) }}</strong>@if ((float) $claim->advance_deducted > 0), less the advance of {{ $claim->pay_currency }} {{ $money($claim->advance_deducted) }}@endif, leaves <strong>{{ $claim->pay_currency }} {{ $money($claim->payable) }}</strong>{{ (float) $claim->payable < 0 ? ' to be paid back' : '' }}. {{ $claim->paymentLabel() }}.</p>
            @if ($claim->rates)
                <p class="muted">Exchange rates: @foreach ($claim->rates as $currency => $rate)1 {{ $currency }} = {{ $rateText((float) $rate) }} {{ $claim->pay_currency }}@if (! $loop->last), @endif @endforeach{{ $claim->rates_source ? '('.$claim->rates_source.')' : '' }}</p>
            @endif
        @endif
        @if ($claim->status === HrExpenseClaim::DECLINED && $claim->decision_note)
            <p>Declined by {{ $claim->decider?->name ?? 'the approver' }}: {{ $claim->decision_note }}</p>
        @endif
        @if ($claim->trip_report && $claim->status !== HrExpenseClaim::DRAFT)
            <h3>Trip report</h3>
            <p style="white-space:pre-line">{{ $claim->trip_report }}</p>
        @endif

        @if ($isOwner && $claim->status === HrExpenseClaim::DRAFT)
            <details class="hr-action hr-action-main" open style="margin-top:10px">
                <summary>{{ $claim->lines->isEmpty() ? 'Add an expense' : 'Add another expense' }}</summary>
                <form method="POST" action="{{ route('hr.travel.claims.lines.store', $claim) }}" enctype="multipart/form-data" style="margin-top:10px">
                    @csrf
                    @include('hr.travel._expense-fields', ['key' => 'line', 'categories' => $claim->categories()])
                    <button type="submit">Add expense</button>
                </form>
            </details>

            <form method="POST" action="{{ route('hr.travel.claims.submit', $claim) }}" data-confirm="Submit the claim? It cannot be changed afterwards." style="margin-top:14px">
                @csrf
                @if ($claim->trip)
                    <div class="field">
                        <label for="claim-report">Trip report: what the trip achieved, in a few lines</label>
                        <textarea id="claim-report" name="trip_report" rows="4" maxlength="3000" class="hrc-input" style="width:100%" required>{{ old('trip_report') }}</textarea>
                    </div>
                @endif
                @if ($deadline && $today->greaterThan($deadline))
                    <div class="field">
                        <label for="claim-late">Why the claim is late</label>
                        <input id="claim-late" name="late_reason" maxlength="300" required value="{{ old('late_reason') }}" style="width:100%">
                    </div>
                @endif
                <button type="submit" class="primary">Submit the claim</button>
            </form>
        @endif
    </div>

    @if ($approvedAsManagerByViewer)
        <div class="card" id="decide">
            <h2>Waiting for someone else in HR</h2>
            <p class="muted">You approved this claim as the manager{{ $claim->manager_approved_at ? ' on '.$claim->manager_approved_at->format('j M Y') : '' }}. Someone else in HR, or an administrator, approves it for payment; there is nothing more for you to do.</p>
        </div>
    @endif
    @if ($canApprove || $canSettle)
        <div class="card" id="decide">
            <h2>{{ $canSettle ? 'Approve for payment' : 'Approve as manager' }}</h2>
            @if ($canApprove)
                @if ($standsIn)
                    <p class="muted">You would be approving in place of {{ $managerName ?? 'the manager' }}. Someone else in HR, or an administrator, then approves it for payment. To approve the payment yourself, leave this step to the manager.</p>
                @endif
                <form method="POST" action="{{ route('hr.travel.claims.approve', $claim) }}">
                    @csrf
                    <button type="submit" class="primary">Approve</button>
                </form>
            @endif
            @if ($canSettle)
                <form method="POST" action="{{ route('hr.travel.claims.settle', $claim) }}">
                    @csrf
                    @method('PUT')
                    <p class="muted">This claim is paid in {{ $currency }}{{ $company && strtoupper($company->currency) === $currency ? ', the currency of '.$company->name : '' }}.@if ($toConvert !== []) The rates are filled in from {{ $claim->rates_source ?? $conversion['source'] }}; change one only when a different rate was agreed.@endif</p>
                    @if ($toConvert !== [])
                        <div class="fields">
                            @foreach ($toConvert as $code)
                                <div class="field">
                                    <label for="rate-{{ $code }}">1 {{ $code }} in {{ $currency }}</label>
                                    <input id="rate-{{ $code }}" type="number" name="rates[{{ $code }}]" min="0" step="any" required value="{{ old('rates.'.$code, $rates[$code]) }}">
                                </div>
                            @endforeach
                        </div>
                    @endif
                    <div class="fields">
                        <div class="field">
                            <label><input type="radio" name="method" value="{{ HrExpenseClaim::PAID_WITH_SALARY }}" @checked(old('method', HrExpenseClaim::PAID_WITH_SALARY) === HrExpenseClaim::PAID_WITH_SALARY)> Paid with salary in</label>
                            <input type="month" name="payment_month" value="{{ old('payment_month', $today->format('Y-m')) }}" aria-label="Salary month">
                        </div>
                        <div class="field">
                            <label><input type="radio" name="method" value="{{ HrExpenseClaim::PAID_DIRECTLY }}" @checked(old('method') === HrExpenseClaim::PAID_DIRECTLY)> Paid directly on</label>
                            <input type="date" name="paid_on" value="{{ old('paid_on') }}" aria-label="Payment date">
                        </div>
                    </div>
                    <button type="submit" class="primary">Approve for payment</button>
                </form>
            @endif
            <form method="POST" action="{{ route('hr.travel.claims.decline', $claim) }}" class="row" style="gap:6px;margin-top:10px">
                @csrf
                <input name="note" maxlength="300" placeholder="Why it is declined" aria-label="Why it is declined" required>
                <button type="submit">Decline</button>
            </form>
        </div>
    @endif
</x-layouts.app>
