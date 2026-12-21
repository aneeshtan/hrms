{{-- The gross-to-net table of a run paid from here, and its bank files once it is approved. Expects $run, $lines,
     $bankProblems and $companyProblems. --}}
@php
    $money = fn (?string $value): string => $value === null ? '—' : number_format((float) $value, 2);
@endphp
<div class="card" id="net-pay">
    <h2>Gross to net ({{ $lines->count() }})</h2>
    <p class="meta">Monthly components are paid for the calendar days employed. Unpaid leave is the fixed monthly earnings ÷ days in the month for each unpaid day. Loan instalments are taken last and only from what is left; if deductions are still larger than pay, net pay is nil and the shortfall is carried to the next run. Open a person below for their full breakdown.</p>
    <div class="scroll">
        <table>
            <thead><tr><th>Name</th><th>Currency</th><th>Earnings</th><th>Deductions</th><th>Net pay</th><th>Employer costs</th><th>Flags</th><th>Payslip</th></tr></thead>
            <tbody>
                @foreach ($lines as $line)
                    @php $result = $line->calculationResult(); @endphp
                    <tr>
                        <td>{{ $line->user?->name }}</td>
                        <td>{{ $line->currency }}</td>
                        @if ($result === null)
                            <td colspan="5" class="muted">Not worked out yet. Gather the lines again.</td>
                        @else
                            <td>{{ $money($result['gross']) }}</td>
                            <td>{{ $money($result['total_deductions']) }}</td>
                            <td><strong>{{ $money($result['net']) }}</strong></td>
                            <td>{{ $money($result['employer_cost']) }}</td>
                            <td>
                                @if ((float) $result['shortfall'] > 0)<span class="pill pill-red">Shortfall {{ $money($result['shortfall']) }} carried</span>@endif
                                @if ($result['flags'] !== [])<span class="pill pill-amber">{{ count($result['flags']) }} to note</span>@endif
                            </td>
                        @endif
                        <td>@if ($result !== null)<a href="{{ route('hr.payslips.show', $line) }}">{{ $run->payslips_released_at ? 'Payslip' : 'Preview' }}</a>@endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>

<div class="card" id="bank-files">
    <h2>Bank files</h2>
    @if (! $run->isApproved())
        <p class="muted">The WPS file, the bank advice and the payroll journal are made once someone other than the preparer has checked the run.</p>
    @else
        <ul>
            <li><a href="{{ route('hr.payroll.runs.wps', $run) }}">WPS salary information file (SIF)</a> for the UAE Wage Protection System</li>
            <li><a href="{{ route('hr.payroll.runs.advice', $run) }}">Bank advice</a>: name, IBAN, amount, currency and reference, for any bank</li>
            <li><a href="{{ route('hr.payroll.runs.journal', $run) }}">Payroll journal</a> by cost centre and general ledger code, for Finance</li>
        </ul>
        <p class="meta">Each download is recorded in the audit log.</p>
        @foreach ($companyProblems as $problem)
            <p><span class="pill pill-amber">WPS</span> {{ $problem }} <a href="{{ route('hr.payroll.components', ['company' => $run->company_id]) }}#settings">Add it</a>.</p>
        @endforeach
        @if ($bankProblems !== [])
            <h3>Left out of the files ({{ count($bankProblems) }})</h3>
            <p class="meta">These people are not in the WPS file; those with no IBAN or nothing to pay are not in the bank advice either. Fix their staff file, then download again.</p>
            <ul>
                @foreach ($bankProblems as $problem)
                    <li><strong>{{ $problem['name'] }}</strong>: {{ implode(' ', $problem['reasons']) }}</li>
                @endforeach
            </ul>
        @endif
    @endif
</div>
