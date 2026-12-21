@php
    $profile = $line->user?->employeeProfile;
    $money = fn (string|float $amount): string => number_format((float) $amount, 2);
    $companyName = $run->company?->name ?? $brand->organisationName();
@endphp
<x-layouts.app title="Payslip {{ $run->period() }}">
    @push('styles')
        <link rel="stylesheet" href="{{ asset('assets/css/hr-payslip.css') }}?v={{ @filemtime(public_path('assets/css/hr-payslip.css')) }}">
    @endpush
    @include('hr.partials.nav')

    <div class="payslip-actions row">
        <button type="button" class="primary" data-payslip-print>Print</button>
        @if ($own)
            <a href="{{ route('hr.people.file', $line->user_id) }}#payslips">All my payslips</a>
        @else
            <a href="{{ route('hr.payroll.runs.show', $run) }}">Back to the run</a>
        @endif
        @unless ($released)
            <span class="pill pill-amber">Not released: {{ strtolower(\App\Models\HrPayrollRun::STATUSES[$run->status] ?? $run->status) }} run</span>
        @endunless
    </div>

    <article class="payslip" aria-label="Payslip">
        <header class="payslip-head">
            <div>
                <h1>Payslip</h1>
                <div>{{ $run->period() }}</div>
            </div>
            <div>
                @if ($brand->logoLockupOnLightUrl() !== '')
                    <img src="{{ $brand->logoLockupOnLightUrl() }}" alt="{{ $brand->organisationName() }}">
                @endif
                <div><strong>{{ $companyName }}</strong></div>
            </div>
        </header>

        <dl class="payslip-facts">
            <div><dt>Name</dt><dd>{{ $line->user?->name }}</dd></div>
            <div><dt>Employee no.</dt><dd>{{ $line->employee_no ?? '—' }}</dd></div>
            <div><dt>Job</dt><dd>{{ $profile?->designation ?? '—' }}</dd></div>
            <div><dt>Cost centre</dt><dd>{{ $line->costCentre?->name ?? '—' }}</dd></div>
            <div><dt>Currency</dt><dd>{{ $result['currency'] }}</dd></div>
            <div><dt>Days paid</dt><dd>{{ rtrim(rtrim(number_format((float) $result['days_paid'], 2), '0'), '.') }} of {{ $result['days_in_month'] }}</dd></div>
            <div><dt>Unpaid days</dt><dd>{{ rtrim(rtrim(number_format((float) $result['unpaid_days'], 2), '0'), '.') }}</dd></div>
        </dl>

        <div class="payslip-columns">
            <table>
                <thead><tr><th>Earnings</th><th class="amount">Amount</th></tr></thead>
                <tbody>
                    @forelse ($result['earnings'] as $earning)
                        <tr><td>{{ $earning['label'] }}</td><td class="amount">{{ $money($earning['amount']) }}</td></tr>
                    @empty
                        <tr><td colspan="2">None</td></tr>
                    @endforelse
                </tbody>
                <tfoot><tr><td>Total earnings</td><td class="amount">{{ $money($result['gross']) }}</td></tr></tfoot>
            </table>
            <table>
                <thead><tr><th>Deductions</th><th class="amount">Amount</th></tr></thead>
                <tbody>
                    @forelse ($result['deductions'] as $deduction)
                        <tr><td>{{ $deduction['label'] }}</td><td class="amount">{{ $money($deduction['amount']) }}</td></tr>
                    @empty
                        <tr><td colspan="2">None</td></tr>
                    @endforelse
                </tbody>
                <tfoot><tr><td>Total deductions</td><td class="amount">{{ $money($result['total_deductions']) }}</td></tr></tfoot>
            </table>
        </div>

        <div class="payslip-net"><span>Net pay</span><span>{{ $result['currency'] }} {{ $money($result['net']) }}</span></div>

        @if ((float) $result['shortfall'] > 0 || $result['flags'] !== [])
            <ul class="payslip-flags">
                @foreach ($result['flags'] as $flag)
                    <li>{{ $flag }}</li>
                @endforeach
            </ul>
        @endif

        <h2>Year to date, {{ $run->year }}</h2>
        <table>
            <tbody>
                <tr><td>Earnings</td><td class="amount">{{ $ytd['currency'] }} {{ $money($ytd['gross']) }}</td></tr>
                <tr><td>Deductions</td><td class="amount">{{ $ytd['currency'] }} {{ $money($ytd['deductions']) }}</td></tr>
                <tr><td>Net pay</td><td class="amount">{{ $ytd['currency'] }} {{ $money($ytd['net']) }}</td></tr>
            </tbody>
        </table>

        @if ($result['employer'] !== [])
            <h2>Paid by {{ $companyName }} on top of your pay</h2>
            <table>
                <tbody>
                    @foreach ($result['employer'] as $cost)
                        <tr><td>{{ $cost['label'] }}</td><td class="amount">{{ $money($cost['amount']) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        <p class="payslip-foot">Issued by {{ $companyName }}{{ $run->sent_at ? ' on '.$run->sent_at->format('j F Y') : '' }}. Questions about this payslip go to HR.</p>
    </article>

    <script defer src="{{ asset('assets/js/hr-payslip.js') }}?v={{ @filemtime(public_path('assets/js/hr-payslip.js')) }}"></script>
</x-layouts.app>
