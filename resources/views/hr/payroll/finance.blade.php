<x-layouts.app title="Finance hand-off">
    @include('hr.payroll.partials.top', ['heading' => 'Finance hand-off', 'intro' => 'The month\'s staff cost by cost centre and general ledger code, from the payroll run of the month and the movement in provisions, with the year\'s budgets against actual.'])

    <div class="card">
        @include('hr.payroll.partials.pick')
    </div>

    @if ($company === null)
        <div class="card"><p class="muted">Add a company on the Organisation page first.</p></div>
    @else
        <div class="card">
            <h2>{{ $company->name }}, {{ $month->format('F Y') }}</h2>
            @if ($run === null)
                <p class="muted">The payroll of this month is not open yet. Open it on the monthly inputs page; the cost comes from its run.</p>
            @else
                <p class="meta">From the run of {{ $run->period() }} ({{ strtolower(\App\Models\HrPayrollRun::STATUSES[$run->status] ?? $run->status) }}). Provisions movement is the month's snapshot less the snapshot of the month before. Cost centres come from each person's staff file when the run was gathered.</p>
                @if ($provisionsStatus['message'] !== null)
                    <p><span class="pill {{ $provisionsStatus['ready'] ? 'pill-blue' : 'pill-amber' }}">{{ $provisionsStatus['opening'] ? 'Opening balance' : 'Provisions left out' }}</span> {{ $provisionsStatus['message'] }} @unless ($provisionsStatus['ready']) <a href="{{ route('hr.payroll.provisions', ['company' => $company->id, 'month' => $month->format('Y-m')]) }}">Go to provisions</a>@endunless</p>
                @endif
                <div class="scroll">
                    <table>
                        <thead><tr><th>Cost centre</th><th>GL code</th><th>Currency</th><th>Headcount</th><th>Gross pay</th><th>Provisions movement</th><th>Bonus</th><th>Expenses</th><th>Final settlements</th><th>One-offs</th><th>Total</th></tr></thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr>
                                    <td>{{ $row['cost_centre'] ? $row['cost_centre']->code.' '.$row['cost_centre']->name : 'No cost centre' }}</td>
                                    <td>{{ $row['cost_centre']?->gl_code ?? '—' }}</td>
                                    <td>{{ $row['currency'] }}</td>
                                    <td>{{ $row['headcount'] }}</td>
                                    <td>{{ number_format($row['gross'], 2) }}</td>
                                    <td>{{ $row['provisions'] === null ? '—' : number_format($row['provisions'], 2) }}</td>
                                    <td>{{ number_format($row['bonus'], 2) }}</td>
                                    <td>{{ number_format($row['expenses'], 2) }}</td>
                                    <td>{{ number_format($row['settlement'], 2) }}</td>
                                    <td>{{ number_format($row['one_offs'], 2) }}</td>
                                    <td><strong>{{ number_format($row['total'], 2) }}</strong></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p><a href="{{ route('hr.payroll.finance.export', ['company' => $company->id, 'month' => $month->format('Y-m')]) }}">Download the file for Finance</a> (each download is recorded in the audit log)</p>
            @endif
        </div>

        <div class="card">
            <h2>Budget against actual, {{ $month->year }}</h2>
            @if ($budgets === [])
                <p class="muted">No budget is set for {{ $company->name }} in {{ $month->year }}. Set one on the <a href="{{ route('hr.payroll.index', ['year' => $month->year]) }}#budgets">monthly inputs page</a>.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Cost centre</th><th>Currency</th><th>Headcount budget</th><th>Headcount now</th><th>Budget to date</th><th>Actual to date</th><th>Left to date</th></tr></thead>
                        <tbody>
                            @foreach ($budgets as $row)
                                <tr>
                                    <td>{{ $row['budget']->costCentre ? $row['budget']->costCentre->code.' '.$row['budget']->costCentre->name : 'Whole company' }}</td>
                                    <td>{{ $row['budget']->currency }}</td>
                                    <td>{{ $row['budget']->headcount }}</td>
                                    <td>{{ $row['actual_headcount'] }}</td>
                                    <td>{{ number_format($row['budget_to_date'], 2) }}</td>
                                    <td>{{ number_format($row['actual_cost'], 2) }}</td>
                                    <td>{{ number_format($row['difference'], 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endif
</x-layouts.app>
