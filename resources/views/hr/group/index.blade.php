{{-- The Group page of a head office (App\Http\Controllers\Hr\GroupController): this install and each linked
     subsidiary side by side. Read-only; nothing here is an account or a file of this install. Charts are drawn on the
     server like the Reports dashboard's. --}}
@php
    $rate = fn (?float $value): string => $value === null ? '—' : rtrim(rtrim(number_format($value, 1), '0'), '.').'%';
    $when = fn ($time): string => $time === null ? 'live' : 'as of '.$time->timezone(config('app.timezone'))->format('j M Y, H:i');
    $installNames = $installs;
    $money = fn (float $value): string => number_format($value, 2);
    $total = array_sum(array_column($movement['installs'], 'headcount'));
@endphp
<x-layouts.app title="Group">
    @include('hr.partials.nav')
    @push('styles')
        <link rel="stylesheet" href="{{ asset('assets/css/hr-reports.css') }}?v={{ @filemtime(public_path('assets/css/hr-reports.css')) }}">
        <link rel="stylesheet" href="{{ asset('assets/css/hr-links.css') }}?v={{ @filemtime(public_path('assets/css/hr-links.css')) }}">
    @endpush
    <div class="hr-head">
        <div>
            <h1>Group</h1>
            <p class="muted">This install and the {{ count($installs) - 1 }} {{ count($installs) === 2 ? 'subsidiary' : 'subsidiaries' }} linked to it, as at {{ $today->format('j M Y') }}. A subsidiary's figures are as of its last sync; it chooses what it shares. <a href="{{ route('hr.links.index') }}">Linked installs</a>.</p>
        </div>
    </div>

    <dl class="hr-dash-tiles">
        <div class="hr-dash-tile"><dt>Employed across the group</dt><dd><span class="hr-dash-figure">{{ number_format($total) }}</span></dd></div>
        <div class="hr-dash-tile"><dt>Joined, last 12 months</dt><dd><span class="hr-dash-figure">{{ number_format(array_sum(array_column($movement['installs'], 'joiners'))) }}</span></dd></div>
        <div class="hr-dash-tile"><dt>Left, last 12 months</dt><dd><span class="hr-dash-figure">{{ number_format(array_sum(array_column($movement['installs'], 'leavers'))) }}</span></dd></div>
        <div class="hr-dash-tile"><dt>Installs</dt><dd><span class="hr-dash-figure">{{ count($installs) }}</span></dd></div>
    </dl>

    <div class="hr-dash-grid">
        <div class="card" id="group-installs">
            <h2>Headcount by install</h2>
            @include('hr.reports.partials.bars', ['bars' => $byInstall, 'title' => 'People employed by install', 'empty' => 'Nobody is employed.'])
        </div>
        <div class="card" id="group-movement">
            <h2>Joiners and leavers by month, whole group</h2>
            @include('hr.reports.partials.months', ['monthly' => $movement['monthly']])
        </div>
    </div>

    <div class="card" id="by-install">
        <h2>Headcount and movement by install</h2>
        <div class="scroll">
            <table>
                <thead><tr><th>Install</th><th>Employed</th><th>Joined, 12 months</th><th>Left, 12 months</th><th>Attrition</th><th>Data</th></tr></thead>
                <tbody>
                    @foreach ($movement['installs'] as $row)
                        <tr>
                            <th scope="row">{{ $row['name'] }}@if ($row['link']?->isEnded()) <span class="pill pill-gray">No longer linked</span>@endif</th>
                            @if ($row['shared'] || $row['has_figures'])
                                <td>{{ number_format($row['headcount']) }}</td>
                                <td>{{ number_format($row['joiners']) }}</td>
                                <td>{{ number_format($row['leavers']) }}</td>
                                <td>{{ $rate($row['attrition']) }}</td>
                            @else
                                <td colspan="4" class="muted">Not shared</td>
                            @endif
                            <td>{{ $when($row['fresh']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <div class="card" id="directory">
        <h2>People across the group</h2>
        <p class="muted">Read-only. Each person is shown with the install they belong to; a subsidiary's people are changed only at their own install.</p>
        <form method="GET" action="{{ route('hr.group.index') }}" class="fields" role="search">
            <div class="field">
                <label for="group-q">Search</label>
                <input id="group-q" name="q" maxlength="100" value="{{ $filters['q'] }}" placeholder="Name, email or job title">
            </div>
            <div class="field">
                <label for="group-install">Install</label>
                <select id="group-install" name="install">
                    <option value="">All</option>
                    @foreach ($installs as $key => $name)
                        <option value="{{ $key }}" @selected($filters['install'] === (string) $key)>{{ $name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="group-company">Company</label>
                <select id="group-company" name="company">
                    <option value="">All</option>
                    @foreach ($companies as $key => $name)
                        <option value="{{ $key }}" @selected($filters['company'] === $key)>{{ $name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field"><button type="submit">Show</button></div>
        </form>
        <p>
            <a href="{{ route('hr.group.download', ['format' => 'xlsx'] + array_filter($filters)) }}">Download for Excel</a>
            · <a href="{{ route('hr.group.download', ['format' => 'csv'] + array_filter($filters)) }}">Download as CSV</a>
        </p>
        @if ($directory->isEmpty())
            <p class="muted">Nobody matches.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Name</th><th>Install</th><th>Job title</th><th>Company</th><th>Department</th><th>Work email</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($directory as $person)
                            <tr>
                                <td>{{ $person->name }}</td>
                                <td><span class="hr-install-tag">{{ $installNames[$person->install_key] ?? '' }}</span></td>
                                <td>{{ $person->job_title ?? '—' }}</td>
                                <td>{{ $person->company_name ?? '—' }}</td>
                                <td>{{ $person->department_name ?? '—' }}</td>
                                <td>{{ $person->work_email ?? '—' }}</td>
                                <td>{{ ucfirst((string) $person->status) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $directory->links() }}
        @endif
    </div>

    <div class="card" id="leave">
        <h2>Leave and attendance by install</h2>
        <div class="scroll">
            <table>
                <thead><tr><th>Install</th><th>Approved leave this year (days)</th><th>On leave today</th><th>Absence rate, 30 days</th><th>Late rate, 30 days</th><th>Data</th></tr></thead>
                <tbody>
                    @foreach ($leave as $row)
                        <tr>
                            <th scope="row">{{ $row['name'] }}</th>
                            @if ($row['shared'])
                                <td>{{ rtrim(rtrim(number_format($row['days'], 1), '0'), '.') }}</td>
                                <td>{{ $row['away'] }}</td>
                                <td>{{ $rate($row['absent_rate']) }}</td>
                                <td>{{ $rate($row['late_rate']) }}</td>
                            @else
                                <td colspan="4" class="muted">Not shared</td>
                            @endif
                            <td>{{ $when($row['fresh']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    @if ($pay !== null)
        <div class="card" id="pay">
            <h2>Pay by install</h2>
            <p class="muted">Shown to you because you see pay for the whole group. A subsidiary appears only where it shares pay and this install accepts it. Totals are of the latest approved payroll month.</p>
            <div class="scroll">
                <table>
                    <thead><tr><th>Install</th><th>Month</th><th>Currency</th><th>People paid</th><th>Gross</th><th>Deductions</th><th>Net</th><th>Data</th></tr></thead>
                    <tbody>
                        @foreach ($pay as $row)
                            @forelse ($row['runs']['totals'] as $total)
                                <tr>
                                    <th scope="row">{{ $row['name'] }}</th>
                                    <td>{{ $row['runs']['period'] }}</td>
                                    <td>{{ $total['currency'] }}</td>
                                    <td>{{ number_format($total['people']) }}</td>
                                    <td>{{ $money($total['gross']) }}</td>
                                    <td>{{ $money($total['deductions']) }}</td>
                                    <td>{{ $money($total['net']) }}</td>
                                    <td>{{ $when($row['fresh']) }}</td>
                                </tr>
                            @empty
                                <tr><th scope="row">{{ $row['name'] }}</th><td colspan="6" class="muted">No approved payroll run{{ $row['people'] !== null ? ' yet; pay components of '.$row['people'].' people received' : '' }}.</td><td>{{ $when($row['fresh']) }}</td></tr>
                            @endforelse
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</x-layouts.app>
