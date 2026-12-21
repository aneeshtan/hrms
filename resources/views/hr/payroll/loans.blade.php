@php
    use App\Hr\Payroll\GrossToNet;
    use App\Models\HrLoan;
@endphp
<x-layouts.app title="Loans and advances">
    @include('hr.payroll.partials.top', ['heading' => 'Loans and salary advances', 'intro' => 'Money lent to staff and paid back out of their pay. Only HR whose access includes pay sees this page, and only for the people it covers.'])

    <div class="card" id="loans">
        <h2>Loans and advances ({{ $loans->count() }})</h2>
        <p class="meta">
            HR records a loan or advance and someone else in HR approves it. From its first month, each payroll run of a company paid from here takes the next instalment: the amount ÷ the instalments, rounded down to the cent, and the last one whatever is left. An instalment that does not fit in a month's pay is taken in part or later. The balance counts only runs that were paid.
        </p>
        @if ($loans->isEmpty())
            <p class="muted">No loan or advance is recorded.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Person</th><th>Kind</th><th>Lent</th><th>Instalments</th><th>From</th><th>Repaid</th><th>In runs not yet paid</th><th>Balance</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($loans as $loan)
                            @php $balance = $balances[$loan->id]; @endphp
                            <tr id="loan-{{ $loan->id }}">
                                <td>{{ $loan->user?->name }} <span class="meta">{{ $loan->user?->employeeProfile?->employee_no }}</span></td>
                                <td>{{ $loan->kindLabel() }}<br><span class="meta">{{ $loan->reason }}</span></td>
                                <td>{{ $loan->currency }} {{ number_format((float) $loan->amount, 2) }}</td>
                                <td>{{ $balance['instalments_taken'] }} of {{ $loan->instalments }}</td>
                                <td>{{ $loan->starts_on->format('M Y') }}</td>
                                <td>{{ GrossToNet::money($balance['recovered'] + $balance['cash']) }}</td>
                                <td>{{ GrossToNet::money($balance['scheduled']) }}</td>
                                <td><strong>{{ GrossToNet::money($balance['balance']) }}</strong></td>
                                <td>
                                    <span class="pill {{ HrLoan::PILLS[$loan->status] ?? 'pill-gray' }}">{{ HrLoan::STATUSES[$loan->status] ?? $loan->status }}</span>
                                    @if (in_array($loan->id, $leavers, true)) <span class="pill pill-red">Leaver: recover in the final settlement</span> @endif
                                    @if ($loan->settle_next_run && $loan->status === HrLoan::ACTIVE) <span class="meta">Settled in full by the next run.</span> @endif
                                    <br><span class="meta">Recorded by {{ $loan->preparer?->name ?? '—' }}@if ($loan->approver), decided by {{ $loan->approver->name }}@endif</span>
                                    @if ($loan->note)<br><span class="meta">{{ $loan->note }}</span>@endif
                                </td>
                                <td>
                                    @if ($loan->user_id === $viewer->id)
                                        <span class="meta">Your own: someone else in HR deals with it.</span>
                                    @elseif ($loan->status === HrLoan::PROPOSED)
                                        @if ($loan->prepared_by !== $viewer->id)
                                            <form method="POST" action="{{ route('hr.payroll.loans.approve', $loan) }}" data-confirm="Approve this {{ strtolower($loan->kindLabel()) }}?">
                                                @csrf
                                                <button type="submit" class="primary">Approve</button>
                                            </form>
                                        @else
                                            <span class="meta">You recorded it, so someone else approves it.</span>
                                        @endif
                                        <form method="POST" action="{{ route('hr.payroll.loans.decline', $loan) }}">
                                            @csrf
                                            <input name="note" maxlength="300" placeholder="Why, optional" aria-label="Why it is declined">
                                            <button type="submit">Decline</button>
                                        </form>
                                    @elseif ($loan->status === HrLoan::ACTIVE && $balance['balance'] > 0)
                                        <details>
                                            <summary>Settle early</summary>
                                            <form method="POST" action="{{ route('hr.payroll.loans.settle', $loan) }}">
                                                @csrf
                                                <p><label><input type="radio" name="how" value="payroll" checked> The next payroll run takes the whole balance</label></p>
                                                <p><label><input type="radio" name="how" value="cash"> Paid back in cash (someone else confirms)</label></p>
                                                <input name="note" maxlength="300" placeholder="Receipt or note, optional" aria-label="Note">
                                                <button type="submit">Settle</button>
                                            </form>
                                        </details>
                                    @elseif ($loan->status === HrLoan::SETTLING)
                                        <span class="meta">Cash settlement of {{ $loan->currency }} {{ number_format((float) $loan->cash_settled, 2) }}.</span>
                                        @if ($loan->settlement_by !== $viewer->id)
                                            <form method="POST" action="{{ route('hr.payroll.loans.settle.confirm', $loan) }}" data-confirm="Confirm the cash settlement? The loan closes.">
                                                @csrf
                                                <button type="submit" class="primary">Confirm</button>
                                            </form>
                                        @endif
                                        <form method="POST" action="{{ route('hr.payroll.loans.decline', $loan) }}">
                                            @csrf
                                            <button type="submit">Not settled</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <details class="hr-action" @if ($loans->isEmpty()) open @endif>
            <summary>Record a loan or advance</summary>
            <form method="POST" action="{{ route('hr.payroll.loans.store') }}">
                @csrf
                <div class="fields">
                    @include('hr.partials.person-picker', ['name' => 'user_id', 'id' => 'loan-person', 'label' => 'Person', 'scope' => 'managed', 'required' => true, 'exclude' => $viewer->id, 'placeholder' => 'Type a name'])
                    <div class="field">
                        <label for="loan-kind">Kind</label>
                        <select id="loan-kind" name="kind">
                            @foreach (HrLoan::KINDS as $value => $label)
                                <option value="{{ $value }}" @selected(old('kind') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field"><label for="loan-amount">Amount</label><x-hr.money-input id="loan-amount" name="amount" :value="old('amount')" :currency="null" currency-from="#loan-currency" required /></div>
                    <div class="field"><label for="loan-currency">Currency, three-letter code</label><input id="loan-currency" name="currency" minlength="3" maxlength="3" placeholder="Their pay currency" value="{{ old('currency') }}"></div>
                    <div class="field"><label for="loan-instalments">Monthly instalments</label><input id="loan-instalments" name="instalments" type="number" min="1" max="120" value="{{ old('instalments', 1) }}" required></div>
                    <div class="field"><label for="loan-start">First instalment in</label><input id="loan-start" name="starts_on" type="month" value="{{ old('starts_on', $defaultMonth) }}" required></div>
                    <div class="field"><label for="loan-reason">What for</label><input id="loan-reason" name="reason" maxlength="200" value="{{ old('reason') }}" required></div>
                </div>
                <p class="meta">The money itself is paid to the person outside payroll, by Finance.</p>
                <button type="submit" class="primary">Record</button>
            </form>
        </details>
    </div>
</x-layouts.app>
