{{-- A list of released payslips with net pay and a link to each. Expects $payslipLines (Payslips::of). --}}
@if ($payslipLines->isEmpty())
    <p class="muted">No payslip yet.</p>
@else
    <div class="scroll">
        <table>
            <thead><tr><th>Month</th><th>Company</th><th>Net pay</th><th></th></tr></thead>
            <tbody>
                @foreach ($payslipLines as $payslipLine)
                    <tr>
                        <td>{{ $payslipLine->run->period() }}</td>
                        <td>{{ $payslipLine->run->company?->name }}</td>
                        <td>{{ $payslipLine->currency }} {{ number_format((float) $payslipLine->net_pay, 2) }}</td>
                        <td><a href="{{ route('hr.payslips.show', $payslipLine) }}">Open and print</a></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
