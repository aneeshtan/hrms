@php
    use App\Hr\Attendance\DayStatus;
    use App\Models\EmployeeProfile;
    use App\Models\HrAttendanceImport;

    $minutes = fn (int $total): string => intdiv($total, 60).'h '.str_pad((string) ($total % 60), 2, '0', STR_PAD_LEFT).'m';
    $number = fn (float $value): string => rtrim(rtrim(number_format($value, 1), '0'), '.');
    $monthQuery = fn (\Carbon\CarbonImmutable $m): array => array_filter(['month' => $m->format('Y-m'), 'date' => $date->toDateString()] + $filters);
@endphp
<x-layouts.app title="Attendance">
    @push('styles')
        <link rel="stylesheet" href="{{ asset('assets/css/hr-roster.css') }}?v={{ @filemtime(public_path('assets/css/hr-roster.css')) }}">
    @endpush
    @include('hr.partials.nav')
    <h1>Attendance</h1>
    <p class="muted">Your days in the office, read from the door scanner. Office hours are {{ $myHours['start'] }} to {{ $myHours['end'] }}, with {{ $myHours['grace'] }} minutes' grace{{ $countsLateness ? '' : '; late arrivals are not counted' }}. Public holidays and approved leave are already taken into account.</p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    @unless ($doorCounts)
        <p class="card" role="note">
            <strong>{{ $countsFrom?->gt($today) ? 'Door attendance starts on '.$countsFrom->format('l j F Y').'.' : 'Door attendance has not started yet.' }}</strong>
            Until then nobody is counted as absent or late, and you have nothing to explain.
            @if ($managesGroup) <a href="#door-start">{{ $countsFrom ? 'See the start date' : 'See what is needed to start' }}</a> @endif
        </p>
    @endunless

    @include('hr.attendance.partials.my-shifts-and-clock')

    <div class="card" id="my-month">
        <h2>My month: {{ $month->format('F Y') }}</h2>
        <p class="row" style="gap:12px">
            <a href="{{ route('hr.attendance.index', $monthQuery($month->subMonth())) }}#my-month">Previous month</a>
            <a href="{{ route('hr.attendance.index', $monthQuery($month->addMonth())) }}#my-month">Next month</a>
        </p>
        @if ($myScannerId === null)
            <p class="muted">Your door scanner ID is not on your file yet, so your days are not tracked. HR links it.</p>
        @endif
        <p>
            {{ $myTotals['working_days'] }} working days · {{ $number($myTotals['present_days']) }} present · {{ $number($myTotals['unexplained_absence_days']) }} absent without a reason · {{ $myTotals['late_days'] }} late
            @if ($myTotals['unpaid_leave_days'] > 0) · {{ $number($myTotals['unpaid_leave_days']) }} unpaid leave @endif
            @if ($myPaidOvertime) · {{ $number($myTotals['overtime_hours_approved']) }} overtime hours approved @endif
        </p>
        <div class="scroll">
            <table>
                <thead><tr><th>Day</th><th>Status</th><th>In and out</th><th>Scanner note</th><th>Overtime</th><th>Explanation</th></tr></thead>
                <tbody>
                    @foreach ($myMonth as $key => $day)
                        @continue($key > $today->toDateString())
                        <tr>
                            <td>{{ \Carbon\CarbonImmutable::parse($key)->format('D j M') }}@if ($day->shiftLabel) <span class="meta">{{ $day->shiftLabel }}</span>@endif</td>
                            <td><span class="pill {{ $day->pill() }}">{{ $day->label() }}</span></td>
                            <td>{{ $day->times() }}</td>
                            <td>{{ $day->scannerExceptions ?? '—' }}</td>
                            <td>
                                @if ($day->overtimeClaimed > 0)
                                    @if ($myPaidOvertime)
                                        {{ $minutes($day->overtimeClaimed) }} claimed{{ $day->overtimeApproved === null ? ', waiting' : ', '.$minutes($day->overtimeApproved).' approved' }}
                                    @else
                                        Comp off instead: <a href="{{ route('hr.index') }}#comp-off-ask">ask for credit</a>
                                    @endif
                                @else
                                    —
                                @endif
                            </td>
                            <td>
                                @if ($day->explanation && $day->explanation->status !== \App\Models\HrAttendanceExplanation::REJECTED)
                                    <span class="pill {{ $day->explanation->status === 'accepted' ? 'pill-green' : 'pill-amber' }}">{{ \App\Models\HrAttendanceExplanation::STATUSES[$day->explanation->status] }}</span>
                                @elseif ($day->explainable())
                                    @if ($day->explanation)
                                        <span class="meta">Rejected{{ $day->explanation->decision_note ? ': '.$day->explanation->decision_note : '' }}.</span>
                                    @endif
                                    <details class="hr-action">
                                        <summary>Explain</summary>
                                        <form method="POST" action="{{ route('hr.attendance.explanations.store') }}">
                                            @csrf
                                            <input type="hidden" name="work_date" value="{{ $key }}">
                                            <div class="fields">
                                                <div class="field"><label for="why-{{ $key }}">What happened</label><textarea id="why-{{ $key }}" name="reason" rows="2" maxlength="500" required></textarea></div>
                                                <div class="field"><label for="in-{{ $key }}">Arrived at (optional)</label><input id="in-{{ $key }}" type="time" name="corrected_in"></div>
                                                <div class="field"><label for="out-{{ $key }}">Left at (optional)</label><input id="out-{{ $key }}" type="time" name="corrected_out"></div>
                                            </div>
                                            <button type="submit" class="primary">Send explanation</button>
                                        </form>
                                    </details>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    @if ($seesOthers)
        <div class="card" id="explanations">
            <h2>Explanations waiting ({{ $explanationsWaiting->count() }})</h2>
            @if ($explanationsWaiting->isEmpty())
                <p class="muted">Nothing is waiting for you.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Person</th><th>Day</th><th>Scanner showed</th><th>Reason</th><th>Times they give</th><th>Decision</th></tr></thead>
                        <tbody>
                            @foreach ($explanationsWaiting as $explanation)
                                <tr>
                                    <td>{{ $explanation->user->name }}</td>
                                    <td>{{ $explanation->work_date->format('D j M Y') }}</td>
                                    <td>{{ DayStatus::STATUSES[$explanation->original_status]['label'] ?? $explanation->original_status }}</td>
                                    <td>{{ $explanation->reason }}</td>
                                    <td>{{ $explanation->corrected_in ? substr($explanation->corrected_in, 0, 5) : '—' }} – {{ $explanation->corrected_out ? substr($explanation->corrected_out, 0, 5) : '—' }}</td>
                                    <td>
                                        <form method="POST" action="{{ route('hr.attendance.explanations.decide', $explanation) }}" class="row">
                                            @csrf @method('PUT')
                                            <input type="text" name="note" maxlength="200" placeholder="Note (optional)" aria-label="Note">
                                            <button type="submit" name="decision" value="accept" class="primary">Accept</button>
                                            <button type="submit" name="decision" value="reject">Reject</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        @if ($overtimeWaiting->isNotEmpty())
            <div class="card" id="overtime">
                <h2>Overtime to approve ({{ $overtimeWaiting->count() }})</h2>
                <p class="muted">Overtime the scanner counted is only claimed. Approve the minutes that were asked for; only approved minutes reach payroll.</p>
                <div class="scroll">
                    <table>
                        <thead><tr><th>Person</th><th>Day</th><th>In and out</th><th>Claimed</th><th>Approve</th></tr></thead>
                        <tbody>
                            @foreach ($overtimeWaiting as $otDay)
                                <tr>
                                    <td>{{ $otDay->user->name }}</td>
                                    <td>{{ $otDay->work_date->format('D j M Y') }}</td>
                                    <td>{{ $otDay->first_in ? substr($otDay->first_in, 0, 5) : '—' }} – {{ $otDay->last_out ? substr($otDay->last_out, 0, 5) : '—' }}</td>
                                    <td>{{ $minutes($otDay->overtime_minutes) }}</td>
                                    <td>
                                        <form method="POST" action="{{ route('hr.attendance.overtime.decide', $otDay) }}" class="row">
                                            @csrf @method('PUT')
                                            <input type="number" name="approved_minutes" min="0" max="{{ $otDay->overtime_minutes }}" value="{{ $otDay->overtime_minutes }}" aria-label="Minutes approved" style="width:90px"> minutes
                                            <button type="submit" class="primary">Save</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        <div class="card" id="board">
            <h2>{{ $readsScope ? 'Everyone' : 'My team' }} on {{ $date->format('l j M Y') }}</h2>
            <form method="GET" action="{{ route('hr.attendance.index') }}" class="fields">
                <input type="hidden" name="month" value="{{ $month->format('Y-m') }}">
                <div class="field"><label for="board-date">Day</label><input id="board-date" type="date" name="date" value="{{ $date->toDateString() }}"></div>
                <div class="field">
                    <label for="board-company">Company</label>
                    <select id="board-company" name="company">
                        <option value="{{ $readsScope && $companies->count() > 1 ? \App\Hr\CompanyFilter::ALL : '' }}" @selected(in_array($filters['company'], [null, \App\Hr\CompanyFilter::ALL], true))>All</option>
                        @foreach ($companies as $company)
                            <option value="{{ $company->id }}" @selected($filters['company'] === $company->id)>{{ $company->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="board-department">Department</label>
                    <select id="board-department" name="department">
                        <option value="">All</option>
                        @foreach ($departments as $department)
                            <option value="{{ $department->id }}" @selected($filters['department'] === $department->id)>{{ $department->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="board-status">Status</label>
                    <select id="board-status" name="status">
                        <option value="">All</option>
                        @foreach (DayStatus::STATUSES as $key => $status)
                            <option value="{{ $key }}" @selected($filters['status'] === $key)>{{ $status['label'] }}</option>
                        @endforeach
                    </select>
                </div>
                @if ($readsScope)
                    <div class="field"><label for="board-search">Name</label><input id="board-search" type="search" name="q" value="{{ $filters['q'] }}" maxlength="100"></div>
                @endif
                <div class="field"><button type="submit">Show</button></div>
            </form>
            @if ($filters['status'] !== null && $peoplePage->hasPages())
                <p class="muted">The status is looked for among the {{ $peoplePage->count() }} people of this page.</p>
            @endif
            @if ($boardPeople->isEmpty())
                <p class="muted">Nobody matches.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Person</th><th>Department</th><th>Company</th><th>Status</th><th>In and out</th><th>Scanner note</th><th>Overtime</th></tr></thead>
                        <tbody>
                            @foreach ($boardPeople as $person)
                                @php $day = $board[$person->id][$date->toDateString()]; @endphp
                                <tr>
                                    <td>{{ $person->name }}</td>
                                    <td>{{ $person->department?->name ?? '—' }}</td>
                                    <td>{{ $person->employeeProfile?->company?->name ?? '—' }}</td>
                                    <td><span class="pill {{ $day->pill() }}">{{ $day->label() }}</span></td>
                                    <td>{{ $day->times() }}</td>
                                    <td>{{ $day->scannerExceptions ?? '—' }}</td>
                                    <td>
                                        @if ($day->overtimeClaimed > 0)
                                            {{ $minutes($day->overtimeClaimed) }} claimed{{ $paidOvertime[$person->id] ? '' : ', comp off instead' }}
                                        @else
                                            —
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            @include('hr.attendance.partials.pager', ['rows' => $peoplePage])
        </div>

        @include('hr.attendance.partials.month-grid')
    @endif

    @if ($managesHr)
        @if ($managesGroup)
        <div class="card" id="imports">
            <h2>Upload scanner files</h2>
            <p class="muted">In the BioStar console, open Time &amp; Attendance, run the Daily report and export it as CSV. Upload one or more files; a file may hold one day or many. Uploading a later export of the same day replaces what was read before, so the morning file is completed by the evening one. People are matched by the scanner's User ID only.</p>
            <form method="POST" action="{{ route('hr.attendance.imports.store') }}" enctype="multipart/form-data" class="row">
                @csrf
                <input type="file" name="files[]" accept=".csv,text/csv" multiple required aria-label="Scanner CSV files">
                <button type="submit" class="primary">Read the files</button>
            </form>

            @foreach ($justImported as $import)
                <h3>{{ $import->file_name }}</h3>
                <p>{{ $import->rows_read }} rows read: {{ $import->rows_created }} new, {{ $import->rows_updated }} updated, {{ $import->rows_unchanged }} unchanged, {{ $import->rows_rejected }} rejected. {{ count($import->unmatched()) }} scanner {{ count($import->unmatched()) === 1 ? 'ID is' : 'IDs are' }} not linked to anyone yet.</p>
                @foreach ($import->error_report['notes'] ?? [] as $note)
                    <p class="muted">{{ $note }}</p>
                @endforeach
                @if ($import->errors() !== [])
                    <div class="scroll">
                        <table>
                            <thead><tr><th>Line</th><th>Problem</th></tr></thead>
                            <tbody>
                                @foreach ($import->errors() as $error)
                                    <tr><td>{{ $error['line'] }}</td><td>{{ $error['message'] }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            @endforeach

            <details>
                <summary>Recent imports</summary>
                <div class="scroll">
                    <table>
                        <thead><tr><th>When</th><th>From</th><th>File</th><th>Read</th><th>New</th><th>Updated</th><th>Unchanged</th><th>Rejected</th></tr></thead>
                        <tbody>
                            @forelse ($recentImports as $import)
                                <tr>
                                    <td>{{ $import->created_at->setTimezone(\App\Hr\WorkingCalendar::TIMEZONE)->format('j M H:i') }}</td>
                                    <td>{{ $import->source === HrAttendanceImport::API ? 'Bot' : ($import->user?->name ?? '—') }}</td>
                                    <td>{{ $import->file_name }}</td>
                                    <td>{{ $import->rows_read }}</td>
                                    <td>{{ $import->rows_created }}</td>
                                    <td>{{ $import->rows_updated }}</td>
                                    <td>{{ $import->rows_unchanged }}</td>
                                    <td>{{ $import->rows_rejected }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="8">No files yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </details>
        </div>
        @endif

        @if ($managesGroup)
        <div class="card" id="unmatched">
            <h2>Scanner IDs not linked ({{ $unmatched->count() }})</h2>
            @if ($unmatched->isEmpty())
                <p class="muted">Every scanner ID seen in the files is linked to someone.</p>
            @else
                <p class="muted">The name and department are what the scanner file says; choose the {{ app(\App\Branding\Branding::class)->productName() }} person for each ID. The days kept for an ID are attached as soon as it is linked.</p>
                @if ($unlinkedCapped)
                    <p class="muted">Only the first {{ \App\Http\Controllers\Hr\AttendanceController::LINK_CHOICES }} people without a scanner ID are offered, by name. Link anyone else from their staff file.</p>
                @endif
                <form method="POST" action="{{ route('hr.attendance.links.store') }}">
                    @csrf @method('PUT')
                    <div class="scroll">
                        <table>
                            <thead><tr><th>Scanner ID</th><th>Name in the file</th><th>Department in the file</th><th>Days kept</th><th>Last day</th><th>Person</th></tr></thead>
                            <tbody>
                                @foreach ($unmatched as $row)
                                    <tr>
                                        <td>{{ $row['scanner_user_id'] }}</td>
                                        <td>{{ $row['name'] ?: '—' }}</td>
                                        <td>{{ $row['department'] ?: '—' }}</td>
                                        <td>{{ $row['days'] }}</td>
                                        <td>{{ $row['last'] }}</td>
                                        <td>
                                            <select name="links[{{ $row['scanner_user_id'] }}]" aria-label="Person for scanner ID {{ $row['scanner_user_id'] }}">
                                                <option value="">Not yet</option>
                                                @foreach ($unlinkedStaff as $member)
                                                    <option value="{{ $member->id }}">{{ $member->name }}</option>
                                                @endforeach
                                            </select>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <button type="submit" class="primary">Link the chosen IDs</button>
                </form>
            @endif
        </div>
        @endif

        <div class="card" id="door-start">
            <h2>Start of door attendance</h2>
            @if (! $managesGroup)
                <p class="muted">{{ $countsFrom ? 'Days count from '.$countsFrom->format('l j F Y').'.' : 'Door attendance has not started yet.' }} HR for the whole group starts and stops it.</p>
            @elseif ($countsFrom)
                <p><span class="pill {{ $doorCounts ? 'pill-green' : 'pill-amber' }}">{{ $doorCounts ? 'Started' : 'Not counting yet' }}</span> Days count from {{ $countsFrom->format('l j F Y') }}. Days before it are never held against anyone.</p>
                @unless ($doorReady['automatic'])
                    <p><span class="pill pill-amber">Check the daily report</span> {{ $doorReady['last'] ? 'It last arrived on its own on '.$doorReady['last']->format('j M Y').', on '.$doorReady['reports'].' of the last '.\App\Hr\Attendance\DoorStart::REPORT_WINDOW.' days.' : 'It has not arrived on its own in the last '.\App\Hr\Attendance\DoorStart::REPORT_WINDOW.' days.' }}</p>
                @endunless
                <form method="POST" action="{{ route('hr.attendance.start') }}" data-confirm="Stop door attendance? Absences and late arrivals disappear and nobody is asked to explain a day until you start it again.">
                    @csrf @method('PUT')
                    <input type="hidden" name="stop" value="1">
                    <button type="submit">Stop door attendance</button>
                </form>
            @else
                <p class="muted">Until you start it, nobody is shown as absent or late, asked to explain a day or reported to their manager. You can still see who used the door.</p>
                <ul class="hr-todo">
                    <li>
                        <span class="hr-todo-text"><strong>The daily report arrives on its own</strong><span class="hr-todo-detail">Arrived on {{ $doorReady['reports'] }} of the last {{ \App\Hr\Attendance\DoorStart::REPORT_WINDOW }} days; {{ \App\Hr\Attendance\DoorStart::REPORT_DAYS }} are needed. Files uploaded by hand do not count.</span></span>
                        <span class="pill {{ $doorReady['automatic'] ? 'pill-green' : 'pill-gray' }}">{{ $doorReady['automatic'] ? 'Done' : 'Not yet' }}</span>
                    </li>
                </ul>
                @if ($doorReady['ready'])
                    <form method="POST" action="{{ route('hr.attendance.start') }}" style="margin-top:20px">
                        @csrf @method('PUT')
                        <div class="fields">
                            <div class="field">
                                <label for="counts-from">First day that counts</label>
                                <input id="counts-from" type="date" name="counts_from" min="{{ $today->toDateString() }}" value="{{ old('counts_from') }}" required>
                            </div>
                        </div>
                        <label class="row" style="flex-wrap:nowrap;align-items:flex-start;margin-bottom:12px"><input type="checkbox" name="told" value="1" required> Everyone has been told to use the door when they arrive and leave</label>
                        @error('told') <p class="errors">{{ $message }}</p> @enderror
                        <button type="submit" class="primary">Start door attendance</button>
                    </form>
                @endif
            @endif
        </div>

        <div class="card" id="settings">
            <h2>Office hours and overtime</h2>
            <p class="muted">A company left blank follows the company-wide line. Someone arriving after the start time plus the grace minutes is late. Overtime is paid to the employment types and grades ticked here; everyone else takes comp off instead.</p>
            @unless ($managesGroup)
                <p class="muted">The company-wide line is {{ $hoursDefault['start'] }} to {{ $hoursDefault['end'] }} with {{ $hoursDefault['grace'] }} minutes' grace, and late arrivals are {{ $countsLateness ? '' : 'not ' }}counted. HR for the whole group sets these; you set the lines of your companies.</p>
            @endunless
            <form method="POST" action="{{ route('hr.attendance.settings') }}">
                @csrf @method('PUT')
                @if ($managesGroup)
                <label class="row"><input type="checkbox" name="count_lateness" value="1" @checked($countsLateness)> Count late arrivals</label>
                <div class="field">
                    <label for="scanner-date-order">Scanner date order</label>
                    <select id="scanner-date-order" name="scanner_date_order">
                        @foreach (\App\Hr\Attendance\BiostarDailyReport::DATE_ORDERS as $order => $orderLabel)
                            <option value="{{ $order }}" @selected($scannerDateOrder === $order)>{{ $orderLabel }}</option>
                        @endforeach
                    </select>
                    <p class="muted">Used only for a file whose dates are written like 03/04/2026 and do not show which part is the day. Dates written year first, like 2026/04/03, are always clear.</p>
                </div>
                @endif
                <div class="scroll">
                    <table>
                        <thead><tr><th>Applies to</th><th>Start</th><th>End</th><th>Grace (minutes)</th><th>Overtime paid to</th><th>And grades</th></tr></thead>
                        <tbody>
                            @foreach (($managesGroup ? ['default' => ['name' => 'All companies', 'hours' => $hoursDefault]] : []) + collect($hoursByCompany)->mapWithKeys(fn ($hours, $id) => [$id => ['name' => optional($hourCompanies->firstWhere('id', $id))->name ?? 'Company '.$id, 'hours' => $hours]])->all() as $key => $line)
                                @php $own = $key === 'default' || $line['hours']['own']; @endphp
                                <tr>
                                    <td>{{ $line['name'] }}</td>
                                    <td><input type="time" name="hours[{{ $key }}][start]" value="{{ $own ? $line['hours']['start'] : '' }}" aria-label="Start for {{ $line['name'] }}" @required($key === 'default')></td>
                                    <td><input type="time" name="hours[{{ $key }}][end]" value="{{ $own ? $line['hours']['end'] : '' }}" aria-label="End for {{ $line['name'] }}" @required($key === 'default')></td>
                                    <td><input type="number" name="hours[{{ $key }}][grace]" min="0" max="180" value="{{ $own ? $line['hours']['grace'] : '' }}" aria-label="Grace for {{ $line['name'] }}" style="width:80px"></td>
                                    <td>
                                        @foreach (EmployeeProfile::EMPLOYMENT_TYPES as $type => $typeLabel)
                                            <label><input type="checkbox" name="hours[{{ $key }}][overtime_types][]" value="{{ $type }}" @checked($own && in_array($type, $line['hours']['overtime_types'], true))> {{ $typeLabel }}</label>
                                        @endforeach
                                    </td>
                                    <td><input type="text" name="hours[{{ $key }}][overtime_grades]" value="{{ $own ? implode(', ', $line['hours']['overtime_grades']) : '' }}" placeholder="A, B" aria-label="Grades for {{ $line['name'] }}" style="width:100px"></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <button type="submit" class="primary">Save office hours</button>
            </form>
        </div>

        @include('hr.attendance.partials.clock-rules')
    @endif
    @if ($clockEnabled)
        <script defer src="{{ asset('assets/js/hr-clock.js') }}?v={{ @filemtime(public_path('assets/js/hr-clock.js')) }}"></script>
    @endif
</x-layouts.app>
