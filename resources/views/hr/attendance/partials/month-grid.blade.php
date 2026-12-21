{{-- Everyone's month: a row a person, a column a day, with what needs attention counted beside the name. --}}
@php
    use App\Hr\Attendance\DayStatus;
    use Carbon\CarbonImmutable;

    $gridDays = collect(array_keys($grid[$gridPeople->first()?->id] ?? []))->map(fn (string $key): array => [
        'key' => $key,
        'date' => CarbonImmutable::parse($key),
        'today' => $key === $today->toDateString(),
        'off' => $gridPeople->every(fn ($person): bool => $grid[$person->id][$key]->status === DayStatus::OFF),
    ]);
    $thisMonth = $month->format('Y-m') === $today->format('Y-m');
@endphp
<div class="card" id="month">
    <h2>{{ $readsScope ? 'Everyone' : 'My team' }} by month</h2>
    <div class="hr-cal-bar">
        <div class="hr-cal-period">
            <a class="hr-cal-step" href="{{ route('hr.attendance.index', $monthQuery($month->subMonth())) }}#month" aria-label="Previous month">&larr;</a>
            <strong>{{ $month->format('F Y') }}</strong>
            <a class="hr-cal-step" href="{{ route('hr.attendance.index', $monthQuery($month->addMonth())) }}#month" aria-label="Next month">&rarr;</a>
            @unless ($thisMonth)<a href="{{ route('hr.attendance.index', $monthQuery($today->startOfMonth())) }}#month">Back to this month</a>@endunless
        </div>
        <a href="{{ route('hr.attendance.download', array_filter(['month' => $month->format('Y-m'), 'company' => is_int($filters['company']) ? $filters['company'] : null])) }}">Download the month for payroll (CSV)</a>
    </div>

    @if ($gridPeople->isEmpty())
        <p class="muted">Nobody matches.</p>
    @else
        <ul class="hr-att-legend" aria-label="What the letters mean">
            @foreach (DayStatus::STATUSES as $key => $status)
                @continue($status['letter'] === '')
                <li><span class="hr-att is-{{ $key }}">{{ $status['letter'] }}</span> {{ $status['label'] }}</li>
                @if ($key === DayStatus::LEAVE)
                    <li><span class="hr-att is-leave">H</span> Half day of leave</li>
                @endif
            @endforeach
        </ul>
        <div class="scroll hr-cal-scroll" tabindex="0" role="region" aria-label="Attendance in {{ $month->format('F Y') }}">
            <table class="hr-cal hr-att-grid">
                <thead>
                    <tr>
                        <th scope="col" class="hr-cal-person">Person</th>
                        <th scope="col" class="hr-att-sum">Present</th>
                        <th scope="col" class="hr-att-sum">Absent</th>
                        <th scope="col" class="hr-att-sum is-last">Late</th>
                        @foreach ($gridDays as $gridDay)
                            <th scope="col" @class(['hr-att-day', 'is-weekend' => $gridDay['off'], 'is-today' => $gridDay['today']]) title="{{ $gridDay['date']->format('l j F') }}">
                                <span class="hr-cal-weekday">{{ substr($gridDay['date']->format('D'), 0, 2) }}</span>
                                <span class="hr-cal-date">{{ $gridDay['date']->format('j') }}</span>
                            </th>
                        @endforeach
                        <th scope="col" class="hr-att-sum is-first">Working days</th>
                        <th scope="col" class="hr-att-sum">Overtime hours</th>
                        <th scope="col" class="hr-att-sum">Unpaid leave</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($gridPeople as $person)
                        @php
                            $sums = $gridTotals[$person->id];
                            $absent = $sums['unexplained_absence_days'];
                        @endphp
                        <tr>
                            <th scope="row" class="hr-cal-person">{{ $person->name }}</th>
                            <td @class(['hr-att-sum', 'is-zero' => $sums['present_days'] == 0])>{{ $number($sums['present_days']) }}</td>
                            <td @class(['hr-att-sum', 'is-zero' => $absent == 0, 'is-bad' => $absent > 0])>{{ $number($absent) }}</td>
                            <td @class(['hr-att-sum', 'is-last', 'is-zero' => $sums['late_days'] == 0, 'is-warn' => $sums['late_days'] > 0])>{{ $sums['late_days'] }}</td>
                            @foreach ($gridDays as $gridDay)
                                @php $day = $grid[$person->id][$gridDay['key']]; @endphp
                                <td @class(['hr-att-day', 'is-weekend' => $day->status === DayStatus::OFF, 'is-today' => $gridDay['today']]) title="{{ $gridDay['date']->format('D j M') }}: {{ $day->label() }}{{ $day->firstIn === null ? '' : ', '.$day->times() }}">@if ($day->letter() !== '')<span class="hr-att is-{{ $day->status }}">{{ $day->letter() }}</span>@endif</td>
                            @endforeach
                            <td class="hr-att-sum is-first">{{ $sums['working_days'] }}</td>
                            <td @class(['hr-att-sum', 'is-zero' => ! $paidOvertime[$person->id] || $sums['overtime_hours_approved'] == 0])>{{ $paidOvertime[$person->id] ? $number($sums['overtime_hours_approved']) : '—' }}</td>
                            <td @class(['hr-att-sum', 'is-zero' => $sums['unpaid_leave_days'] == 0])>{{ $number($sums['unpaid_leave_days']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @include('hr.attendance.partials.pager', ['rows' => $peoplePage])
    @endif
</div>
