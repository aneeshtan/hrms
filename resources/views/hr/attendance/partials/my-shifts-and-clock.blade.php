{{-- The person's own part of the Attendance page: links to the roster and the file import, clock-in from the phone,
     and their shifts for the coming two weeks once a roster sets any of those days. --}}
@php
    use App\Models\HrClockPunch;
    $rosteredSoon = collect($myShifts)->contains(fn ($shift) => $shift->isRostered());
@endphp
@if ($setsRoster || $managesHr)
    <p class="roster-actions">
        @if ($setsRoster)<a href="{{ route('hr.attendance.roster') }}" class="pill pill-blue">Roster and shifts</a>@endif
        @if ($managesHr)<a href="{{ route('hr.attendance.file-import') }}" class="pill pill-gray">Import an attendance file</a>@endif
    </p>
@endif

@if ($clockEnabled)
    <div class="card" id="clock">
        <h2>Clock in from your phone</h2>
        <form method="POST" action="{{ route('hr.attendance.clock') }}">
            @csrf
            <button type="submit" class="primary clock-button" data-clock-button @if ($clockAnywhere) data-clock-anywhere @endif>{{ $clockNext === HrClockPunch::OUT ? 'Clock out' : 'Clock in' }}</button>
            <p class="clock-status meta" data-clock-status role="status" aria-live="polite"></p>
        </form>
        @if ($myPunches->isNotEmpty())
            <p>Today: @foreach ($myPunches as $punch){{ $punch->direction === HrClockPunch::IN ? 'in' : 'out' }} {{ substr($punch->local_time, 0, 5) }}{{ $punch->distance_m !== null ? ' ('.$punch->distance_m.' m from the site)' : '' }}{{ $loop->last ? '' : ' · ' }}@endforeach</p>
        @endif
        <p class="meta">
            {{ $clockAnywhere ? 'You may clock in from anywhere.' : 'Clock in only when you are at your site: the button works inside its boundary.' }}
            Your phone gives its location once, at the moment you press the button; nothing is tracked in between. Only you and HR who look after you see where a punch was made.
        </p>
    </div>
@endif

@if ($rosteredSoon)
    <div class="card" id="my-shifts">
        <h2>My shifts</h2>
        <ul class="my-shifts">
            @foreach ($myShifts as $key => $shift)
                <li>
                    <strong>{{ \Carbon\CarbonImmutable::parse($key)->format('D j M') }}</strong>
                    <span class="shift-tag {{ $shift->colourClass() }}">{{ $shift->label() }}</span>
                </li>
            @endforeach
        </ul>
    </div>
@endif
