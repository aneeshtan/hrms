@php
    use App\Models\HrPayrollRun;

    $money = fn (?string $value): string => $value === null ? '—' : number_format((float) $value, 2);
@endphp
<x-layouts.app title="Payroll {{ $run->company?->name }} {{ $run->period() }}">
    @include('hr.payroll.partials.top', ['heading' => 'Payroll of '.$run->company?->name.', '.$run->period(), 'intro' => $engine
        ? 'Each person\'s pay from gross to net, worked out here from the inputs below. It is worked out again whenever the run changes, until it is marked paid. Opening this page is recorded in the audit log.'
        : 'The inputs for the payroll provider. The provider works out tax, social security and net pay. Opening this page is recorded in the audit log.'])

    <div class="card">
        <p>
            <span class="pill {{ HrPayrollRun::PILLS[$run->status] ?? 'pill-gray' }}">{{ HrPayrollRun::STATUSES[$run->status] ?? $run->status }}</span>
            Prepared or last changed by {{ $run->preparer?->name ?? '—' }}.
            @if ($run->checked_by) Checked by {{ $run->checker?->name ?? '—' }} on {{ $run->checked_at?->format('j M Y') }}. @endif
            @if ($run->sent_at) Sent to the provider by {{ $run->sender?->name ?? '—' }} on {{ $run->sent_at->format('j M Y') }}: {{ $run->sent_note }} @endif
            @if ($run->locked_at) Locked by {{ $run->locker?->name ?? '—' }} on {{ $run->locked_at->format('j M Y') }}. @endif
        </p>
        <p>Totals:
            @forelse ($totals as $currency => $sum)
                <strong>{{ $currency }}</strong> gross {{ number_format($sum['gross'], 2) }}, bonus {{ number_format($sum['bonus'], 2) }}, expenses {{ number_format($sum['expenses'], 2) }}, settlements {{ number_format($sum['settlement'], 2) }}, one-offs {{ number_format($sum['one_offs'], 2) }}@if (! $loop->last); @endif
            @empty
                nobody on this payroll.
            @endforelse
        </p>
        @if ($engine)
            <p>Net pay:
                @forelse ($netTotals as $currency => $sum)
                    <strong>{{ $currency }}</strong> earnings {{ \App\Hr\Payroll\GrossToNet::money($sum['gross']) }}, deductions {{ \App\Hr\Payroll\GrossToNet::money($sum['deductions']) }}, <strong>net {{ \App\Hr\Payroll\GrossToNet::money($sum['net']) }}</strong>, employer costs {{ \App\Hr\Payroll\GrossToNet::money($sum['employer']) }}@if ($sum['shortfall'] > 0), shortfalls carried {{ \App\Hr\Payroll\GrossToNet::money($sum['shortfall']) }} @endif @if (! $loop->last); @endif
                @empty
                    not worked out yet. Gather the lines again.
                @endforelse
            </p>
        @endif
        @if ($otherCurrencyBonuses > 0)
            <p><span class="pill pill-amber">{{ $otherCurrencyBonuses }} {{ $otherCurrencyBonuses === 1 ? 'bonus is' : 'bonuses are' }} in another currency</span> and left out of the totals. Open the working of each person noted below, then pay it separately or record the bonus in the pay currency.</p>
        @endif
        <p class="meta">
            Bonuses, final settlements, expense claims and overtime approved after their month's run was sent are brought forward into the next run, as the working shows.
            @unless ($hasAttendance) Attendance is not available yet, so overtime is not shown and unpaid days come from approved unpaid leave. @endunless
            @unless ($hasExpenses) Expense claims are not available yet, so expenses are empty. @endunless
            Days paid are calendar days employed in the month ÷ days in the month.
        </p>
        <p><a href="{{ route('hr.payroll.runs.export', $run) }}">Download the file for the provider</a> (each download is recorded in the audit log)</p>

        @if ($run->isOpen())
            <form method="POST" action="{{ route('hr.payroll.runs.assemble', $run) }}" data-confirm="Gather the lines again from what is on file now? One-off lines are kept. The run goes back to draft.">
                @csrf
                <button type="submit">Gather again</button>
            </form>
        @endif
        @if ($run->status === HrPayrollRun::DRAFT)
            @if ($checkRefusal === null)
                <form method="POST" action="{{ route('hr.payroll.runs.check', $run) }}" data-confirm="Mark the payroll of {{ $run->period() }} as checked?">
                    @csrf
                    <button type="submit" class="primary">Mark as checked</button>
                </form>
            @else
                <p class="meta">{{ $checkRefusal }}</p>
            @endif
        @elseif ($run->status === HrPayrollRun::CHECKED)
            <form method="POST" action="{{ route('hr.payroll.runs.sent', $run) }}">
                @csrf
                <div class="fields">
                    <div class="field"><label for="sent-note">{{ $engine ? 'How it was paid (for example, the WPS file uploaded to the bank)' : 'How and to whom it was sent' }}</label><input id="sent-note" name="note" maxlength="300" required></div>
                </div>
                <button type="submit" class="primary">{{ $engine ? 'Mark as paid and release the payslips' : 'Mark as sent to the provider' }}</button>
            </form>
        @elseif ($run->status === HrPayrollRun::SENT)
            <form method="POST" action="{{ route('hr.payroll.runs.lock', $run) }}" data-confirm="Lock the payroll of {{ $run->period() }}? It no longer changes.">
                @csrf
                <button type="submit" class="primary">Lock the run</button>
            </form>
        @endif
    </div>

    @if ($engine)
        @include('hr.payroll.partials.net-pay')
    @endif

    <div class="card">
        <h2>{{ $engine ? 'Inputs' : 'People' }} ({{ $lines->count() }})</h2>
        <div class="scroll">
            <table>
                <thead><tr><th>Employee no.</th><th>Name</th><th>Cost centre</th><th>Currency</th><th>Basic</th><th>Housing</th><th>Transport</th><th>Other</th><th>Gross for days paid</th><th>Days paid</th><th>Unpaid days</th><th>Overtime hours</th><th>Expenses</th><th>Bonus</th><th>Settlement</th><th>One-offs</th><th>Note</th></tr></thead>
                <tbody>
                    @foreach ($lines as $line)
                        <tr>
                            <td>{{ $line->employee_no ?? '—' }}</td>
                            <td>{{ $line->user?->name }}</td>
                            <td>{{ $line->costCentre?->code ?? '—' }}</td>
                            <td>{{ $line->currency }}</td>
                            <td>{{ $money($line->basic) }}</td>
                            <td>{{ $money($line->housing) }}</td>
                            <td>{{ $money($line->transport) }}</td>
                            <td>{{ $money($line->other) }}</td>
                            <td><strong>{{ $money($line->gross) }}</strong></td>
                            <td style="white-space:nowrap">{{ (float) $line->days_paid }} of {{ $line->days_in_month }}</td>
                            <td>{{ (float) $line->unpaid_days }}</td>
                            <td>{{ $line->overtime_hours === null ? 'Not available' : (float) $line->overtime_hours }}</td>
                            <td>{{ $line->expenses === null ? 'Not available' : $money($line->expenses) }}</td>
                            <td>{{ $money($line->bonus) }}</td>
                            <td>{{ $money($line->settlement) }}</td>
                            <td>{{ number_format($line->oneOffTotal(), 2) }}</td>
                            <td>{{ $line->note ?? '' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <h2>Working and one-off lines</h2>
        @foreach ($lines as $line)
            <details>
                <summary>{{ $line->user?->name }}@if ($line->oneOffItems() !== []) · {{ count($line->oneOffItems()) }} one-off @endif</summary>
                <ul>
                    @foreach ($line->workingSteps() as $step)
                        <li>{{ $step }}</li>
                    @endforeach
                </ul>
                @if ($engine && $line->calculationResult() !== null)
                    @include('hr.payroll.partials.breakdown', ['result' => $line->calculationResult(), 'line' => $line])
                @endif
                @if ($line->oneOffItems() !== [])
                    <table>
                        <thead><tr><th>One-off</th><th>Amount</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($line->oneOffItems() as $index => $item)
                                <tr>
                                    <td>{{ $item['label'] }}</td>
                                    <td>{{ $item['amount'] < 0 ? 'Deduction' : 'Allowance' }} {{ $line->currency }} {{ number_format(abs((float) $item['amount']), 2) }}</td>
                                    <td>
                                        @if ($run->isOpen() && $line->user_id !== $viewer->id)
                                            <form method="POST" action="{{ route('hr.payroll.one-offs.destroy', [$run, $line, $index]) }}" data-confirm="Remove this one-off line? The run goes back to draft.">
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
                @endif
                @if ($run->isOpen() && $line->user_id !== $viewer->id)
                    <form method="POST" action="{{ route('hr.payroll.one-offs.store', [$run, $line]) }}">
                        @csrf
                        <div class="fields">
                            @if ($oneOffComponents->isNotEmpty())
                                <div class="field">
                                    <label for="one-off-component-{{ $line->id }}">Component</label>
                                    <select id="one-off-component-{{ $line->id }}" name="component">
                                        <option value="">Other</option>
                                        @foreach ($oneOffComponents as $component)
                                            <option value="{{ $component->code }}">{{ $component->name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            @endif
                            <div class="field"><label for="one-off-label-{{ $line->id }}">What it is for</label><input id="one-off-label-{{ $line->id }}" name="label" maxlength="120" @if ($oneOffComponents->isEmpty()) required @else placeholder="The component's name when empty" @endif></div>
                            <div class="field">
                                <label for="one-off-direction-{{ $line->id }}">Kind</label>
                                <select id="one-off-direction-{{ $line->id }}" name="direction">
                                    <option value="allowance">Allowance (paid)</option>
                                    <option value="deduction">Deduction</option>
                                </select>
                            </div>
                            <div class="field"><label for="one-off-amount-{{ $line->id }}">Amount ({{ $line->currency }})</label><x-hr.money-input id="one-off-amount-{{ $line->id }}" name="amount" :currency="$line->currency" required /></div>
                        </div>
                        <button type="submit">Add the one-off line</button>
                    </form>
                @elseif ($line->user_id === $viewer->id)
                    <p class="meta">This is your own line, so someone else in HR, or an administrator, changes it.</p>
                @endif
            </details>
        @endforeach
    </div>
</x-layouts.app>
