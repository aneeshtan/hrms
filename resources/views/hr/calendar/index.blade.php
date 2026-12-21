<x-layouts.app title="Team calendar">
    @include('hr.partials.nav')
    <div class="hr-head">
        <div>
            <h1>Team calendar</h1>
            <p class="muted">Leave taken and asked for, a row a person.</p>
        </div>
    </div>

    <div class="hr-cal-bar">
        <div class="hr-cal-period">
            <a class="hr-cal-step" href="{{ $previous }}" aria-label="Earlier">&larr;</a>
            <strong>{{ $title }}</strong>
            <a class="hr-cal-step" href="{{ $next }}" aria-label="Later">&rarr;</a>
            @unless ($isNow)<a href="{{ $thisPeriod }}">Back to today</a>@endunless
        </div>
        <div class="hr-cal-views" role="group" aria-label="Period shown">
            <a href="{{ $weekLink }}" @if ($view === 'week') aria-current="true" @endif>Week</a>
            <a href="{{ $monthLink }}" @if ($view === 'month') aria-current="true" @endif>Month</a>
        </div>
    </div>

    @if ($companies->isNotEmpty() || $people->total() > \App\Hr\TeamCalendar::PER_PAGE || $search !== '')
        <form method="GET" action="{{ route('hr.calendar.index') }}" class="fields">
            <input type="hidden" name="view" value="{{ $view }}">
            <input type="hidden" name="date" value="{{ $from->toDateString() }}">
            @if ($companies->isNotEmpty())
                <div class="field">
                    <label for="cal-company">Company</label>
                    <select id="cal-company" name="company">
                        <option value="{{ \App\Hr\CompanyFilter::ALL }}" @selected($selectedCompany === null)>All</option>
                        @foreach ($companies as $company)
                            <option value="{{ $company->id }}" @selected($selectedCompany === $company->id)>{{ $company->name }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            <div class="field"><label for="cal-search">Name</label><input id="cal-search" type="search" name="q" value="{{ $search }}" maxlength="100"></div>
            <div class="field"><button type="submit">Show</button></div>
        </form>
    @endif

    <ul class="hr-cal-legend" aria-label="What the colours mean">
        <li><span class="hr-cal-entry is-leave">Leave</span></li>
        <li><span class="hr-cal-entry is-leave_waiting">Leave asked for</span></li>
    </ul>

    @if ($rows === [])
        <p class="muted">There is nobody to show.</p>
    @else
        @if ($empty)
            <p class="muted">Nobody has leave in this period.</p>
        @endif
        <div class="scroll hr-cal-scroll">
            <table class="hr-cal is-{{ $view }}">
                <thead>
                    <tr>
                        <th scope="col" class="hr-cal-person">Person</th>
                        @foreach ($days as $day)
                            <th scope="col" @class(['is-weekend' => $day['weekend'], 'is-today' => $day['today']])>
                                @if ($view === 'month')
                                    <a href="{{ route('hr.calendar.index', ['view' => 'week', 'date' => $day['date']] + $keep) }}" title="Open the week of {{ $day['day'] }}">
                                        <span class="hr-cal-weekday">{{ substr($day['weekday'], 0, 2) }}</span>
                                        <span class="hr-cal-date">{{ $day['number'] }}</span>
                                    </a>
                                @else
                                    <span class="hr-cal-weekday">{{ $day['weekday'] }}</span>
                                    <span class="hr-cal-date">{{ $day['day'] }}</span>
                                @endif
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            <th scope="row" class="hr-cal-person">{{ $row['name'] }}</th>
                            @foreach ($days as $day)
                                <td @class(['is-weekend' => $day['weekend'], 'is-today' => $day['today']])>
                                    @foreach ($row['cells'][$day['date']] ?? [] as $entry)
                                        <span class="hr-cal-entry is-{{ $entry['kind'] }}" title="{{ trim($entry['time'].' '.$entry['label'].' · '.$entry['detail'], ' ·') }}">
                                                @if ($entry['time'] !== '')<span class="hr-cal-time">{{ $entry['time'] }}</span>@endif
                                                <span class="hr-cal-label">{{ $entry['label'] }}</span>
                                                @if ($view === 'week' && $entry['detail'] !== '')<span class="hr-cal-detail">{{ $entry['detail'] }}</span>@endif
                                            </span>
                                    @endforeach
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @include('hr.attendance.partials.pager', ['rows' => $people])
        @if ($view === 'month')
            <p class="muted">Each mark is one entry: point at it to read it, or choose a day to open its week.</p>
        @endif
    @endif
</x-layouts.app>
