@php
    use App\Hr\Reports\Workforce;
    use App\Models\HrReportSchedule;

    $days = fn (float $number): string => rtrim(rtrim(number_format($number, 1), '0'), '.');
    $peopleUrl = fn (array $filters): ?string => \Illuminate\Support\Facades\Route::has('hr.people.index') ? route('hr.people.index', $filters) : null;
    $figure = function (int|string $value, array $filters) use ($peopleUrl): string {
        $url = $peopleUrl($filters);

        return $url === null ? e((string) $value) : '<a href="'.e($url).'">'.e((string) $value).'</a>';
    };
@endphp
<x-layouts.app title="HR reports">
    @include('hr.partials.nav')
    <h1>Reports</h1>
    @include('hr.reports._tabs', ['current' => 'figures'])

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    @if ($team !== null)
        <div class="card" id="my-team">
            <h2>My team ({{ $team['headcount'] }})</h2>
            <p class="muted">The people who report to you, as at {{ $today->format('j M Y') }}.</p>

            <h3>Away in the next {{ Workforce::TEAM_LEAVE_DAYS }} days</h3>
            @if ($team['on_leave'] === [])
                <p class="muted">Nobody has approved leave in the next {{ Workforce::TEAM_LEAVE_DAYS }} days.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Name</th><th>Away</th></tr></thead>
                        <tbody>
                            @foreach ($team['on_leave'] as $leave)
                                <tr><td>{{ $leave['name'] }}</td><td>{{ $leave['period'] }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <h3>Probations ending</h3>
            @if ($team['probations'] === [])
                <p class="muted">No probation ends in the next {{ Workforce::TEAM_PROBATION_DAYS }} days.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Name</th><th>Probation ends</th></tr></thead>
                        <tbody>
                            @foreach ($team['probations'] as $probation)
                                <tr>
                                    <td>{{ $probation['name'] }}</td>
                                    <td>{{ $probation['ends_on']->format('j M Y') }} @if ($probation['ends_on']->lt($today))<span class="pill pill-red">Overdue</span>@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <h3>Leave taken in {{ $today->year }}</h3>
            @if ($team['headcount'] === 0)
                <p class="muted">Nobody reports to you at the moment.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Name</th><th>Days of approved leave</th></tr></thead>
                        <tbody>
                            @foreach ($team['leave_taken'] as $taken)
                                <tr><td>{{ $taken['name'] }}</td><td>{{ $days($taken['days']) }}</td></tr>
                            @endforeach
                            <tr><th scope="row">Whole team</th><th>{{ $days($team['leave_total']) }}</th></tr>
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endif

    @if ($readsHr)
        @php
            $peak = max(1, max(array_column($monthly, 'headcount')));
            $current = $monthly[count($monthly) - 1];
        @endphp
        <div class="card">
            <form method="GET" action="{{ route('hr.reports.index') }}" class="row" style="gap:10px;align-items:flex-end;flex-wrap:wrap">
                <div class="field" style="margin:0">
                    <label for="reports-as-at">Figures as at</label>
                    <input id="reports-as-at" name="as_at" type="date" value="{{ $asAt->toDateString() }}" max="{{ $today->toDateString() }}">
                </div>
                <button type="submit">Show</button>
                @unless ($asAt->equalTo($today))<a href="{{ route('hr.reports.index') }}">Back to today</a>@endunless
            </form>
            <p class="muted">A person counts as employed on a day when they had joined by then and had not yet left. Someone with no joining date on their file counts while their account is active.</p>
            @unless ($wholeGroup)
                <p class="muted">The figures cover only the people you {{ $managesHr ? 'look after' : 'can see' }}.</p>
            @endunless
            <p class="hr-report-actions">
                @if ($managesHr)
                    <a class="pill pill-blue" href="{{ route('hr.reports.master') }}">Employee master</a>
                    <a class="pill pill-blue" href="{{ route('hr.reports.upload') }}">Upload employee files</a>
                @endif
                <a class="pill pill-blue" href="{{ route('hr.reports.figures.download', ['format' => 'xlsx', 'as_at' => $asAt->toDateString()]) }}">Download these figures as Excel</a>
                <a class="pill pill-blue" href="{{ route('hr.reports.figures.download', ['format' => 'csv', 'as_at' => $asAt->toDateString()]) }}">CSV</a>
            </p>
        </div>

        <div class="card" id="overview">
            <h2>At a glance today</h2>
            <div class="scroll">
                <table>
                    <thead><tr><th>Employed</th><th>Joined this month</th><th>Joined this year</th><th>Left this month</th><th>Left this year</th><th>Attrition, last 12 months</th><th>On probation</th><th>Documents expiring in {{ Workforce::DOCUMENT_DAYS }} days</th><th>Open requisitions</th></tr></thead>
                    <tbody>
                        <tr>
                            <td>{!! $figure($dashboard['headcount'], ['status' => 'active']) !!}</td>
                            <td>{!! $figure($dashboard['joiners_month'], ['status' => 'joined_month']) !!}</td>
                            <td>{!! $figure($dashboard['joiners_year'], ['status' => 'joined_year']) !!}</td>
                            <td>{!! $figure($dashboard['leavers_month'], ['status' => 'left_month']) !!}</td>
                            <td>{!! $figure($dashboard['leavers_year'], ['status' => 'left_year']) !!}</td>
                            <td>{{ $dashboard['attrition']['rate'] === null ? '—' : $days($dashboard['attrition']['rate']).'%' }}</td>
                            <td>{!! $figure($dashboard['on_probation'], ['status' => 'probation']) !!}</td>
                            <td>{!! $figure($dashboard['documents_expiring'], ['status' => 'documents_expiring']) !!}</td>
                            <td>{{ $dashboard['open_requisitions'] }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <h3>Employed by country and company</h3>
            @if ($dashboard['countries'] === [])
                <p class="muted">Nobody is employed today.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Country</th><th>Company</th><th>Branch</th><th>Employed</th></tr></thead>
                        <tbody>
                            @foreach ($dashboard['countries'] as $country)
                                <tr>
                                    <th scope="row">{{ $country['country'] }}</th><td></td><td></td>
                                    <th>{!! $country['country'] === Workforce::NOT_SET ? e($country['headcount']) : $figure($country['headcount'], ['country' => $country['country'], 'status' => 'active']) !!}</th>
                                </tr>
                                @foreach ($country['companies'] as $company)
                                    <tr>
                                        <td></td><td>{{ $company['name'] }}</td><td></td>
                                        <td>{!! $company['id'] === null ? e($company['headcount']) : $figure($company['headcount'], ['company' => $company['id'], 'status' => 'active']) !!}</td>
                                    </tr>
                                    @foreach ($company['branches'] as $branch)
                                        <tr>
                                            <td></td><td></td><td>{{ $branch['name'] }}</td>
                                            <td>{!! $figure($branch['headcount'], ['company' => $branch['id'], 'status' => 'active']) !!}</td>
                                        </tr>
                                    @endforeach
                                @endforeach
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="muted">A company's figure includes its branches.</p>
            @endif
        </div>

        <div class="card" id="headcount">
            <h2>Headcount: {{ $current['headcount'] }}</h2>
            <p class="muted">People employed at the end of each of the last twelve months; the last month is counted as at {{ $asAt->format('j M Y') }}.</p>
            <svg viewBox="0 0 720 190" role="img" aria-labelledby="headcount-chart-title" style="width:100%;max-width:760px;height:auto">
                <title id="headcount-chart-title">Headcount at the end of each month, {{ $monthly[0]['label'] }} to {{ $current['label'] }}</title>
                <line x1="0" y1="150.5" x2="720" y2="150.5" stroke="currentColor" stroke-opacity="0.25"/>
                @foreach ($monthly as $index => $month)
                    @php $height = round($month['headcount'] / $peak * 120, 1); @endphp
                    <rect x="{{ $index * 60 + 10 }}" y="{{ 150 - $height }}" width="40" height="{{ $height }}" rx="2" fill="var(--blue, #2563eb)"/>
                    <text x="{{ $index * 60 + 30 }}" y="{{ 144 - $height }}" text-anchor="middle" font-size="12" fill="currentColor">{{ $month['headcount'] }}</text>
                    <text x="{{ $index * 60 + 30 }}" y="168" text-anchor="middle" font-size="11" fill="currentColor" fill-opacity="0.7">{{ substr($month['label'], 0, 3) }}</text>
                    <text x="{{ $index * 60 + 30 }}" y="182" text-anchor="middle" font-size="10" fill="currentColor" fill-opacity="0.5">{{ substr($month['label'], -4) }}</text>
                @endforeach
            </svg>
        </div>

        <div class="card" id="movement">
            <h2>Joiners and leavers</h2>
            <p class="muted">
                Attrition over these twelve months:
                <strong>{{ $attrition['rate'] === null ? 'no figure yet' : $days($attrition['rate']).'%' }}</strong>
                ({{ $attrition['leavers'] }} {{ $attrition['leavers'] === 1 ? 'person' : 'people' }} left, over an average headcount of {{ $days($attrition['average']) }}).
            </p>
            <div class="scroll">
                <table>
                    <thead><tr><th>Month</th><th>Headcount</th><th>Joined</th><th>Left</th></tr></thead>
                    <tbody>
                        @foreach ($monthly as $month)
                            <tr><td>{{ $month['label'] }}</td><td>{{ $month['headcount'] }}</td><td>{{ $month['joiners'] }}</td><td>{{ $month['leavers'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        @foreach (Workforce::DIMENSIONS as $dimension => $dimensionLabel)
            <div class="card" id="by-{{ $dimension }}">
                <h2>By {{ strtolower($dimensionLabel) }}</h2>
                @if ($byDimension[$dimension] === [])
                    <p class="muted">Nobody was employed in these twelve months.</p>
                @else
                    <p class="muted">Headcount at each month end, then how many joined and left over the twelve months, attrition over them, and the average years of service of the people employed on {{ $asAt->format('j M Y') }}.</p>
                    <div class="scroll">
                        <table>
                            <thead>
                                <tr>
                                    <th>{{ $dimensionLabel }}</th>
                                    @foreach ($months as $month)<th>{{ $month['label'] }}</th>@endforeach
                                    <th>Joined</th><th>Left</th><th>Attrition</th><th>Average tenure</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($byDimension[$dimension] as $group => $figures)
                                    <tr>
                                        <td>@if ($figures['filter'] !== [] && $peopleUrl($figures['filter']) !== null)<a href="{{ $peopleUrl($figures['filter']) }}">{{ $group }}</a>@else{{ $group }}@endif</td>
                                        @foreach ($figures['headcount'] as $count)<td>{{ $count }}</td>@endforeach
                                        <td>{{ $figures['joiners'] }}</td><td>{{ $figures['leavers'] }}</td>
                                        <td>{{ $figures['attrition'] === null ? '—' : $days($figures['attrition']).'%' }}</td>
                                        <td>{{ $figures['tenure'] === null ? '—' : $days($figures['tenure']).' years' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        @endforeach

        <div class="card" id="grades">
            <h2>Headcount by grade and employment type</h2>
            <div class="scroll">
                <table>
                    <thead><tr><th>Grade</th><th>People</th></tr></thead>
                    <tbody>
                        @forelse ($byGrade as $label => $count)
                            <tr><td>{{ $label }}</td><td>{{ $count }}</td></tr>
                        @empty
                            <tr><td colspan="2" class="muted">Nobody employed on this day.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="scroll">
                <table>
                    <thead><tr><th>Employment type</th><th>People</th></tr></thead>
                    <tbody>
                        @forelse ($byEmploymentType as $label => $count)
                            <tr><td>{{ $label }}</td><td>{{ $count }}</td></tr>
                        @empty
                            <tr><td colspan="2" class="muted">Nobody employed on this day.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card" id="leave">
            <h2>Leave taken in {{ $asAt->year }}</h2>
            @if ($leaveTaken === [])
                <p class="muted">No approved leave starts in {{ $asAt->year }} yet.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Kind of leave</th><th>Days approved</th></tr></thead>
                        <tbody>
                            @foreach ($leaveTaken as $label => $total)
                                <tr><td>{{ $label }}</td><td>{{ $days($total) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        <div class="card" id="documents">
            <h2>Documents expiring in the next {{ Workforce::DOCUMENT_DAYS }} days</h2>
            @if ($expiring === [])
                <p class="muted">No staff document expires between {{ $asAt->format('j M Y') }} and {{ $asAt->addDays(Workforce::DOCUMENT_DAYS)->format('j M Y') }}.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Document</th><th>Expiring</th><th>First one expires</th></tr></thead>
                        <tbody>
                            @foreach ($expiring as $row)
                                <tr><td>{{ $row['kind'] }}</td><td>{{ $row['count'] }}</td><td>{{ $row['earliest']->format('j M Y') }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="muted">Whose documents these are is listed under Documents on <a href="{{ route('hr.index') }}">HR Centre</a>.</p>
            @endif
        </div>

        @if ($payCost !== [])
            <div class="card" id="pay-cost">
                <h2>Monthly pay cost by company</h2>
                <p class="muted">The monthly pay in force on {{ $asAt->format('j M Y') }} of the people employed that day: basic, housing, transport and other together. Each currency is totalled on its own; nothing is converted. Only companies whose pay you may see are listed.</p>
                <div class="scroll">
                    <table>
                        <thead><tr><th>Country</th><th>Company or branch</th><th>Currency</th><th>People</th><th>Monthly total</th></tr></thead>
                        <tbody>
                            @foreach ($payCost as $line)
                                <tr><td>{{ $line['country'] }}</td><td>{{ $line['company'] }}</td><td>{{ $line['currency'] }}</td><td>{{ $line['people'] }}</td><td>{{ number_format($line['total'], 2) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @php $byCurrency = collect($payCost)->groupBy('currency')->map(fn ($lines) => $lines->sum('total')); @endphp
                <p class="muted">Totals: @foreach ($byCurrency as $currency => $total){{ $currency }} {{ number_format($total, 2) }}@if (! $loop->last) · @endif @endforeach</p>
            </div>
        @endif

        @if ($managesHr)
        <div class="card" id="schedules">
            <h2>Scheduled reports ({{ $schedules->count() }})</h2>
            <p class="muted">A scheduled report drops a notice in the bell of the people chosen, once a week (on Monday) or once a month (on the 1st), with a link that opens this page for the period just ended. Nothing is emailed.</p>
            @if ($schedules->isNotEmpty())
                <div class="scroll">
                    <table>
                        <thead><tr><th>Report</th><th>Sent</th><th>To</th><th>Last sent</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($schedules as $schedule)
                                <tr>
                                    <td>{{ $schedule->label() }}</td>
                                    <td>{{ HrReportSchedule::FREQUENCIES[$schedule->frequency] ?? $schedule->frequency }}</td>
                                    <td>{{ collect($schedule->recipient_ids)->map(fn ($id) => $recipientNames[$id] ?? null)->filter()->implode(', ') ?: '—' }}</td>
                                    <td>{{ $schedule->last_sent_on?->format('j M Y') ?? 'Not yet' }}</td>
                                    <td>
                                        <form method="POST" action="{{ route('hr.reports.schedules.destroy', $schedule) }}" data-confirm="Stop sending this report?">
                                            @csrf @method('DELETE')
                                            <button type="submit">Remove</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            <details class="hr-action" @if ($schedules->isEmpty()) open @endif>
                <summary>Schedule a report</summary>
                <form method="POST" action="{{ route('hr.reports.schedules.store') }}">
                    @csrf
                    <div class="fields">
                        <div class="field">
                            <label for="schedule-report">Report</label>
                            <select id="schedule-report" name="report_key" required>
                                @foreach (HrReportSchedule::REPORTS as $key => $report)
                                    <option value="{{ $key }}" @selected(old('report_key') === $key)>{{ $report['label'] }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="schedule-frequency">How often</label>
                            <select id="schedule-frequency" name="frequency" required>
                                @foreach (HrReportSchedule::FREQUENCIES as $key => $label)
                                    <option value="{{ $key }}" @selected(old('frequency', 'monthly') === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <fieldset>
                        <legend>Send to</legend>
                        @foreach ($recipients as $recipient)
                            <p><label><input type="checkbox" name="recipient_ids[]" value="{{ $recipient->id }}" @checked(in_array($recipient->id, array_map('intval', (array) old('recipient_ids', [])), true))> {{ $recipient->name }}</label></p>
                        @endforeach
                    </fieldset>
                    <p class="muted">Only people who look after HR or read HR figures can be chosen. Each person gets the figures for the people they look after, not yours.</p>
                    <button type="submit" class="primary">Schedule</button>
                </form>
            </details>
        </div>
        @endif
    @endif
</x-layouts.app>
