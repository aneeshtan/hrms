<x-layouts.app title="Provisions">
    @include('hr.payroll.partials.top', ['heading' => 'Provisions', 'intro' => 'End-of-service gratuity and unused annual leave each person would be owed at the month end, worked out with the same country rules and arithmetic as a final settlement. These are estimates for the accounts, not amounts paid. Opening this page is recorded in the audit log.'])

    <div class="card">
        @include('hr.payroll.partials.pick')
    </div>

    @if ($company === null)
        <div class="card"><p class="muted">Add a company on the Organisation page first.</p></div>
    @else
        <div class="card">
            <h2>{{ $company->name }} at {{ $month->endOfMonth()->format('j M Y') }}</h2>
            <p class="meta">
                Rules of {{ $result['country'] === 'default' ? 'the default rule set' : $result['country'] }}, from the Resignation & exit page. Leave liability is the unused annual leave earned to date × the daily rate of the same rule.
                {{ $result['previous'] === null ? 'No earlier month-end snapshot, so no movement is shown.' : 'Movement is against the snapshot of '.$result['previous'].'.' }}
                {{ $result['snapshot'] ? 'A snapshot of this month is kept; taking it again replaces it.' : 'No snapshot of this month is kept yet.' }}
            </p>
            @if ($result['totals'] === [])
                <p class="muted">Nobody with a joining date and pay on file works for this company at the month end.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Currency</th><th>Gratuity</th><th>Leave liability</th><th>Total</th><th>Previous snapshot</th><th>Movement</th></tr></thead>
                        <tbody>
                            @foreach ($result['totals'] as $currency => $sum)
                                <tr>
                                    <td>{{ $currency }}</td>
                                    <td>{{ number_format($sum['gratuity'], 2) }}</td>
                                    <td>{{ number_format($sum['leave'], 2) }}</td>
                                    <td><strong>{{ number_format($sum['total'], 2) }}</strong></td>
                                    <td>{{ $sum['previous'] === null ? '—' : number_format($sum['previous'], 2) }}</td>
                                    <td>{{ $sum['movement'] === null ? '—' : number_format($sum['movement'], 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            <form method="POST" action="{{ route('hr.payroll.provisions.snapshot') }}" data-confirm="Keep the provisions of {{ $month->format('F Y') }} as its month-end snapshot?">
                @csrf
                <input type="hidden" name="company_id" value="{{ $company->id }}">
                <input type="hidden" name="month" value="{{ $month->format('Y-m') }}">
                <button type="submit" class="primary">Take month-end snapshot</button>
            </form>
        </div>

        @if ($result['missing'] !== [])
            <div class="card">
                <h2>Left out</h2>
                <ul>@foreach ($result['missing'] as $reason)<li>{{ $reason }}</li>@endforeach</ul>
            </div>
        @endif

        @if ($result['rows'] !== [])
            <div class="card">
                <h2>People ({{ count($result['rows']) }})</h2>
                <div class="scroll">
                    <table>
                        <thead><tr><th>Name</th><th>Currency</th><th>Service, years</th><th>Gratuity</th><th>Unused leave, days</th><th>Leave liability</th><th>Total</th><th>Movement</th><th>Working</th></tr></thead>
                        <tbody>
                            @foreach ($result['rows'] as $row)
                                <tr>
                                    <td>{{ $row['user']->name }}</td>
                                    <td>{{ $row['currency'] }}</td>
                                    <td>{{ number_format($row['service_years'], 2) }}</td>
                                    <td>{{ number_format($row['gratuity'], 2) }}</td>
                                    <td>{{ number_format($row['leave_days'], 2) }}</td>
                                    <td>{{ number_format($row['leave'], 2) }}</td>
                                    <td><strong>{{ number_format($row['total'], 2) }}</strong></td>
                                    <td>{{ $row['movement'] === null ? '—' : number_format($row['movement'], 2) }}</td>
                                    <td class="meta">Gratuity: {{ $row['gratuity_working'] }} Leave: {{ $row['leave_working'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    @endif
</x-layouts.app>
