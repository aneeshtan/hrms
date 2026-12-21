@php
    use App\Hr\Reports\ReportDashboard;

    $rate = fn (?float $value): string => $value === null ? '—' : rtrim(rtrim(number_format($value, 1), '0'), '.').'%';
@endphp
<x-layouts.app title="HR dashboard">
    @include('hr.partials.nav')
    <h1>Reports</h1>
    @include('hr.reports._tabs', ['current' => 'dashboard'])

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif

    <p class="muted">
        As at {{ $today->format('j M Y') }}.
        @if (! $readsHr)
            The figures cover the people who report to you.
        @elseif (! $wholeGroup)
            The figures cover only the people you can see.
        @endif
    </p>

    <dl class="hr-dash-tiles">
        <div class="hr-dash-tile"><dt>Employed</dt><dd><span class="hr-dash-figure">{{ number_format($headcount) }}</span></dd></div>
        @if ($readsHr)
            <div class="hr-dash-tile"><dt>Attrition, last 12 months</dt><dd><span class="hr-dash-figure">{{ $rate($attrition['rate']) }}</span><span class="hr-dash-note">{{ $attrition['leavers'] }} left over an average of {{ rtrim(rtrim(number_format($attrition['average'], 1), '0'), '.') }}</span></dd></div>
            <div class="hr-dash-tile"><dt>Joined this year</dt><dd><span class="hr-dash-figure">{{ $joinersYear }}</span></dd></div>
            <div class="hr-dash-tile"><dt>Left this year</dt><dd><span class="hr-dash-figure">{{ $leaversYear }}</span></dd></div>
        @else
            <div class="hr-dash-tile"><dt>Away in the next 30 days</dt><dd><span class="hr-dash-figure">{{ $onLeave }}</span></dd></div>
            <div class="hr-dash-tile"><dt>Probations ending</dt><dd><span class="hr-dash-figure">{{ $probations }}</span></dd></div>
        @endif
        <div class="hr-dash-tile"><dt>Absence rate, last {{ ReportDashboard::ATTENDANCE_DAYS }} days</dt><dd><span class="hr-dash-figure">{{ $rate($attendance['absent_rate']) }}</span><span class="hr-dash-note">{{ $attendance['absent'] }} of {{ number_format($attendance['days']) }} working days absent without explanation</span></dd></div>
        <div class="hr-dash-tile"><dt>Late rate, last {{ ReportDashboard::ATTENDANCE_DAYS }} days</dt><dd><span class="hr-dash-figure">{{ $rate($attendance['late_rate']) }}</span><span class="hr-dash-note">{{ $attendance['late'] }} late arrivals</span></dd></div>
        @if ($readsHr)
            @foreach ($expiring as $days => $count)
                <div class="hr-dash-tile"><dt>Documents expiring in {{ $days }} days</dt><dd><span class="hr-dash-figure">{{ $count }}</span></dd></div>
            @endforeach
            @if ($openRequisitions !== null)
                <div class="hr-dash-tile"><dt>Open requisitions</dt><dd><span class="hr-dash-figure">{{ $openRequisitions }}</span><span class="hr-dash-note">Approved and not yet filled</span></dd></div>
            @endif
        @endif
    </dl>

    <div class="hr-dash-grid">
        @if ($readsHr)
            <div class="card" id="dash-country">
                <h2>Headcount by country</h2>
                @include('hr.reports.partials.bars', ['bars' => $byCountry, 'title' => 'People employed today by country', 'empty' => 'Nobody is employed today.'])
            </div>
            <div class="card" id="dash-company">
                <h2>Headcount by company</h2>
                @include('hr.reports.partials.bars', ['bars' => array_slice($byCompany, 0, 12), 'title' => 'People employed today by company, branches included', 'empty' => 'Nobody is employed today.'])
                @if (count($byCompany) > 12)<p class="muted">The 12 largest of {{ count($byCompany) }} companies. A company's figure includes its branches.</p>@endif
            </div>
            <div class="card" id="dash-movement">
                <h2>Joiners and leavers by month</h2>
                @include('hr.reports.partials.months', ['monthly' => $monthly])
            </div>
        @endif
        <div class="card" id="dash-leave">
            <h2>Leave taken in {{ $today->year }}</h2>
            @include('hr.reports.partials.bars', ['bars' => $leaveTaken, 'title' => 'Days of approved leave starting this year, by kind of leave', 'empty' => 'No approved leave starts this year yet.'])
        </div>
    </div>

    <h2>Pinned reports</h2>
    @if ($pinned === [])
        <p class="muted">Pin a report you built that groups its rows (for example leave days by department) and it shows here as a chart. <a href="{{ route('hr.reports.custom.index') }}">My reports</a></p>
    @else
        <div class="hr-dash-grid">
            @foreach ($pinned as $tile)
                <div class="card">
                    <h3><a href="{{ route('hr.reports.custom.show', $tile['report']) }}">{{ $tile['report']->name }}</a></h3>
                    @if ($tile['error'] !== null)
                        <p class="muted">{{ $tile['error'] }}</p>
                    @else
                        <p class="muted">{{ $tile['measure'] }}</p>
                        @include('hr.reports.partials.bars', ['bars' => $tile['bars'], 'title' => $tile['report']->name, 'empty' => 'No rows match this report.'])
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</x-layouts.app>
