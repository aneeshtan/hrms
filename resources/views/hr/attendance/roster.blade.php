@php
    use App\Models\HrRosterDay;
    use App\Models\HrShift;
    $query = fn (array $extra = []): array => array_filter(['week' => $week->toDateString()] + $filters + $extra);
    $hidden = ['week' => $week->toDateString()] + array_filter($filters) + array_filter(['page' => $peoplePage->currentPage() > 1 ? $peoplePage->currentPage() : null]);
@endphp
<x-layouts.app title="Roster">
    @push('styles')
        <link rel="stylesheet" href="{{ asset('assets/css/hr-roster.css') }}?v={{ @filemtime(public_path('assets/css/hr-roster.css')) }}">
    @endpush
    @include('hr.partials.nav')
    <h1>Roster</h1>
    <p class="muted">Who works which shift. A day follows the person's weekly pattern unless you set it here; with no pattern it follows their company's office hours and working week. Changes are drafts, shown with a dashed edge, until you publish them: then they count for attendance and each person whose shifts changed is told. <a href="{{ route('hr.attendance.index') }}">Back to Attendance</a></p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    <div class="card" id="roster">
        <h2>Week of {{ $week->format('j F Y') }}</h2>
        <p class="roster-actions">
            <a href="{{ route('hr.attendance.roster', $query(['week' => $week->subWeek()->toDateString()])) }}#roster">Previous week</a>
            <a href="{{ route('hr.attendance.roster', $query(['week' => $week->addWeek()->toDateString()])) }}#roster">Next week</a>
        </p>
        <form method="GET" action="{{ route('hr.attendance.roster') }}" class="fields">
            <input type="hidden" name="week" value="{{ $week->toDateString() }}">
            @if ($companies->isNotEmpty())
                <div class="field">
                    <label for="roster-company">Company</label>
                    <select id="roster-company" name="company">
                        <option value="all">All</option>
                        @foreach ($companies as $company)
                            <option value="{{ $company->id }}" @selected($filters['company'] === $company->id)>{{ $company->name }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            <div class="field">
                <label for="roster-department">Department</label>
                <select id="roster-department" name="department">
                    <option value="">All</option>
                    @foreach ($departments as $department)
                        <option value="{{ $department->id }}" @selected($filters['department'] === $department->id)>{{ $department->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field"><label for="roster-search">Name</label><input id="roster-search" type="search" name="q" value="{{ $filters['q'] }}" maxlength="100"></div>
            <div class="field"><button type="submit">Show</button></div>
        </form>

        <div class="roster-actions">
            <form method="POST" action="{{ route('hr.attendance.roster.copy') }}">
                @csrf
                @foreach ($hidden as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                <button type="submit">Copy last week</button>
            </form>
            <form method="POST" action="{{ route('hr.attendance.roster.publish') }}">
                @csrf
                @foreach ($hidden as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                <button type="submit" class="primary" @disabled($waiting === 0)>Publish ({{ $waiting }} {{ $waiting === 1 ? 'change' : 'changes' }})</button>
            </form>
        </div>

        @if ($people->isEmpty())
            <p class="muted">Nobody matches.</p>
        @else
            <form method="POST" action="{{ route('hr.attendance.roster.days') }}">
                @csrf @method('PUT')
                @foreach ($hidden as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                <div class="scroll">
                    <table class="roster-grid">
                        <thead>
                            <tr>
                                <th>Person</th>
                                @foreach ($dates as $date)<th>{{ $date->format('D j M') }}</th>@endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($people as $person)
                                @php
                                    $profile = $person->employeeProfile;
                                    $options = collect([$profile?->company_id, $profile?->company?->parent_id])->filter()->flatMap(fn ($id) => $shiftsByCompany->get($id, collect()));
                                @endphp
                                <tr>
                                    <td>
                                        {{ $person->name }}
                                        <span class="meta">{{ $profile?->company?->name }}{{ $person->department ? ' · '.$person->department->name : '' }}</span>
                                        @if ($pendingPatterns->has($person->id))<span class="pill pill-amber">Pattern not published</span>@endif
                                    </td>
                                    @foreach ($dates as $date)
                                        @php
                                            $key = $date->toDateString();
                                            $row = $rows->get($person->id.'|'.$key);
                                            $showing = $row?->showing() ?? '';
                                            $now = $effective[$person->id][$key];
                                            $fallback = $row?->published !== null ? 'As the weekly pattern' : ($now->kind === 'general' && array_key_exists($key, $daysOff[$person->id] ?? []) ? 'Weekend or holiday' : $now->label());
                                        @endphp
                                        <td class="{{ $row?->draft !== null ? 'roster-draft' : '' }} {{ array_key_exists($key, $daysOff[$person->id] ?? []) ? 'roster-weekend' : '' }}">
                                            <select name="cells[{{ $person->id }}][{{ $key }}]" aria-label="{{ $person->name }} on {{ $date->format('l j M') }}">
                                                <option value="" @selected($showing === '')>{{ $fallback }}</option>
                                                <option value="{{ HrRosterDay::OFF }}" @selected($showing === HrRosterDay::OFF)>Day off</option>
                                                @foreach ($options as $shift)
                                                    <option value="{{ $shift->id }}" @selected($showing === (string) $shift->id)>{{ $shift->name }} {{ $shift->starts_at }}–{{ $shift->ends_at }}</option>
                                                @endforeach
                                            </select>
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <button type="submit" class="primary">Save the week as a draft</button>
            </form>
            @include('hr.attendance.partials.pager', ['rows' => $peoplePage])

            <details class="hr-action" id="pattern">
                <summary>Set a weekly pattern</summary>
                <form method="POST" action="{{ route('hr.attendance.roster.patterns') }}">
                    @csrf
                    @foreach ($hidden as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                    <div class="fields">
                        <div class="field">
                            <label for="pattern-person">Person</label>
                            <select id="pattern-person" name="user_id" required>
                                @foreach ($people as $person)<option value="{{ $person->id }}">{{ $person->name }}</option>@endforeach
                            </select>
                        </div>
                        <div class="field"><label for="pattern-from">From</label><input id="pattern-from" type="date" name="starts_on" value="{{ $week->toDateString() }}" required></div>
                    </div>
                    <div class="roster-week">
                        @foreach (['1' => 'Monday', '2' => 'Tuesday', '3' => 'Wednesday', '4' => 'Thursday', '5' => 'Friday', '6' => 'Saturday', '7' => 'Sunday'] as $weekday => $dayName)
                            <div class="field">
                                <label for="pattern-{{ $weekday }}">{{ $dayName }}</label>
                                <select id="pattern-{{ $weekday }}" name="week[{{ $weekday }}]">
                                    <option value="">Office hours and working week</option>
                                    <option value="{{ HrRosterDay::OFF }}">Day off</option>
                                    @foreach ($shiftsByCompany->flatten() as $shift)
                                        <option value="{{ $shift->id }}">{{ $shift->name }} {{ $shift->starts_at }}–{{ $shift->ends_at }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endforeach
                    </div>
                    <p class="meta">A shift of another company than the person's is refused. The pattern repeats every week from the date until a later pattern starts.</p>
                    <button type="submit">Save the pattern as a draft</button>
                </form>
            </details>
        @endif
    </div>

    @if ($managesHr)
        <div class="card" id="shifts">
            <h2>Shifts</h2>
            <p class="muted">The shifts of each company you look after. A branch can also use its company's shifts. An end at or before the start is the next day (a night shift). A shift no longer used is switched off rather than removed, so past rosters still read. With no shift rostered, a day follows the company's office hours.</p>
            @if ($allShifts->isNotEmpty())
                <div class="scroll">
                    <table>
                        <thead><tr><th>Company</th><th>Shift</th><th>Change</th></tr></thead>
                        <tbody>
                            @foreach ($allShifts as $shift)
                                <tr>
                                    <td>{{ $shift->company?->name }}</td>
                                    <td><span class="shift-tag {{ $shift->colourClass() }}">{{ $shift->describe() }}</span> <span class="meta">break {{ $shift->break_minutes }} min, grace {{ $shift->grace_minutes }} min{{ $shift->is_active ? '' : ', switched off' }}</span></td>
                                    <td>
                                        <details class="hr-action">
                                            <summary>Change</summary>
                                            @include('hr.attendance.partials.shift-form', ['shift' => $shift])
                                        </details>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            <details class="hr-action">
                <summary>Add a shift</summary>
                @include('hr.attendance.partials.shift-form', ['shift' => null])
            </details>
        </div>
    @endif
</x-layouts.app>
