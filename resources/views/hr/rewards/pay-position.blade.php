@php
    use App\Hr\Rewards\PayPosition;

    $flagPill = fn (string $flag): string => in_array($flag, ['below_min', 'below_minimum_wage'], true) ? 'pill-red' : ($flag === 'above_max' ? 'pill-amber' : 'pill-gray');
@endphp
<x-layouts.app title="Pay against range">
    @include('hr.rewards.partials.top', ['heading' => 'Pay against range', 'intro' => 'Each person\'s gross monthly pay against the approved range of their grade. Compa-ratio is gross pay divided by the midpoint: 1.00 is on the midpoint. Opening this page is recorded in the audit log.'])

    <div class="card">
        @if ($companies->count() > 1)
            <form method="GET" action="{{ route('hr.rewards.pay-position') }}" class="row" style="gap:6px;align-items:end;flex-wrap:wrap">
                <div class="field">
                    <label for="position-company">Company</label>
                    <select id="position-company" name="company">
                        <option value="">Every company you look after</option>
                        @foreach ($companies as $choice)
                            <option value="{{ $choice->id }}" @selected($companyId === $choice->id)>{{ $choice->name }}</option>
                        @endforeach
                    </select>
                </div>
                <button type="submit">Show</button>
            </form>
        @endif
        @if ($rows->isEmpty())
            <p class="muted">Nobody is on staff.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Name</th><th>Grade</th><th>Company</th><th>Gross a month</th><th>Range</th><th>Compa-ratio</th><th>Flags</th></tr></thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td><a href="{{ route('hr.people.file', $row['person']) }}">{{ $row['person']->name }}</a></td>
                                <td>{{ $row['person']->employeeProfile?->grade?->code ?? '—' }}</td>
                                <td>{{ $row['person']->employeeProfile?->company?->name ?? '—' }}</td>
                                <td>{{ $row['gross'] === null ? 'No pay recorded' : $row['currency'].' '.number_format($row['gross'], 2) }}</td>
                                <td>{{ $row['range'] === null ? '—' : $row['range']['currency'].' '.number_format($row['range']['min'], 0).' – '.number_format($row['range']['max'], 0) }}</td>
                                <td>{{ $row['compa_ratio'] === null ? '—' : number_format($row['compa_ratio'], 2) }}</td>
                                <td>
                                    @foreach ($row['flags'] as $flag)
                                        <span class="pill {{ $flagPill($flag) }}">{{ PayPosition::FLAGS[$flag] }}</span>
                                    @endforeach
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @include('hr.rewards.partials.pager', ['rows' => $rows])
            </div>
        @endif
    </div>
</x-layouts.app>
