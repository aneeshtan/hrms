@php
    use App\Hr\LeaveDesk;
    use App\Hr\LeaveImport\PastLeave;

    $rowsWord = fn (int $count): string => $count.' '.($count === 1 ? 'row' : 'rows');
    $people = fn (int $count): string => $count.' '.($count === 1 ? 'person' : 'people');
    $warned = $checked === null ? 0 : count(array_filter($checked['rows'], fn (array $row): bool => $row['warnings'] !== []));
@endphp
<x-layouts.app title="Import past leave">
    @include('hr.partials.nav')
    <h1>Import past leave</h1>
    <p class="muted"><a href="{{ route('hr.index') }}">HR Centre</a> · Load the leave people have already taken, so balances, attendance, reports and payroll show the real dates.</p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    <p class="card" role="note">Imported leave counts in everyone's balance for its year. To see a person's leave, open HR Centre, then the <a href="{{ route('hr.index') }}#tab-people">People</a> tab, and pick the person: their leave in {{ $today->year }} is listed request by request. The <a href="{{ route('hr.calendar.index') }}">Team calendar</a> shows it month by month.</p>
    @foreach (session('hr_payroll_warnings', []) as $payrollWarning)
        <p><span class="pill pill-amber">Payroll</span> {{ $payrollWarning }}</p>
    @endforeach
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    <div class="card">
        <h2>1. Download the template and fill it in</h2>
        <p><a href="{{ route('hr.leave-import.template') }}">Download template</a> <span class="muted">· Columns: {{ implode(', ', PastLeave::COLUMNS) }}</span></p>
        <ul class="muted">
            <li>email or employee_no: one of them names the person. The account must be active.</li>
            <li>from and to: YYYY-MM-DD is safest. Dates with slashes are read as DD/MM/YYYY, or as MM/DD/YYYY when a date in the file can only be read that way; a file mixing both is refused. Both dates on or before today ({{ $today->format('j M Y') }}). One row per stretch of leave, at most {{ PastLeave::MAX_RANGE_DAYS }} days.</li>
            <li>Leave in a year whose balance was already carried forward is refused: undo that carry forward first, or record a balance adjustment.</li>
            <li>half_day: leave it empty, or write am or pm when from and to are the same day.</li>
            <li>note: optional, shown with the request.</li>
            <li>Days are counted the way each person's leave is counted: their company's working week and public holidays, or calendar days where the company counts those.</li>
            <li>Imported leave is saved as approved by you and marked imported. Nobody is notified. You cannot import your own leave.</li>
            <li>Up to {{ number_format(PastLeave::MAX_ROWS) }} rows in one file.</li>
        </ul>
        <details>
            <summary>Kinds of leave a file can name ({{ count($keys) }})</summary>
            <div class="scroll">
                <table>
                    <thead><tr><th>leave_type</th><th>Kind of leave</th><th>For</th></tr></thead>
                    <tbody>
                        @foreach ($keys as $key)
                            <tr><td><code>{{ $key['key'] }}</code></td><td>{{ $key['label'] }}</td><td>{{ $key['applies'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="meta">Comp off is not imported: it is drawn from credit earned by working on a day off.</p>
        </details>
    </div>

    <div class="card" id="check">
        <h2>2. Check the file</h2>
        <p class="muted">Checking reads every row and lists what is wrong with it. Nothing is saved at this step.</p>
        <form method="POST" action="{{ route('hr.leave-import.check') }}" enctype="multipart/form-data">
            @csrf
            <div class="fields">
                <div class="field">
                    <label for="import-file">CSV file</label>
                    <input id="import-file" name="file" type="file" accept=".csv,text/csv" required>
                </div>
            </div>
            <button type="submit" class="primary">Check the file</button>
        </form>
    </div>

    @if ($checked !== null)
        <div class="card" id="result">
            <h2>3. Result of the check</h2>
            <p>
                <span class="pill pill-gray">{{ $rowsWord($checked['total']) }} read</span>
                @if ($checked['with_errors'] > 0)
                    <span class="pill pill-red">{{ $rowsWord($checked['with_errors']) }} with a problem</span>
                @else
                    <span class="pill pill-green">{{ $people($checked['people']) }}, {{ LeaveDesk::days($checked['days']) }}</span>
                @endif
                @if ($warned > 0)<span class="pill pill-amber">{{ $rowsWord($warned) }} with a payroll warning</span>@endif
            </p>
            @if ($checked['dates'] !== null)
                <p><span class="pill pill-amber">Dates</span> {{ $checked['dates'] }}</p>
            @endif
            @if ($checked['with_errors'] > 0)
                <p><strong>Nothing can be saved while a row has a problem.</strong> Correct the file and check it again.</p>
            @else
                <p class="muted">Nothing has been saved yet.</p>
            @endif

            <div class="scroll">
                <table>
                    <thead><tr><th>Row</th><th>Person</th><th>Leave</th><th>From</th><th>To</th><th>Days</th><th>Problems and warnings</th></tr></thead>
                    <tbody>
                        @foreach ($checked['rows'] as $row)
                            <tr>
                                <td>{{ $row['row'] }}</td>
                                <td>{{ $row['name'] }}</td>
                                <td>{{ $row['type_label'] }}</td>
                                <td>{{ $row['from'] ?? '—' }}</td>
                                <td>{{ $row['to'] ?? '—' }}@if ($row['half_day'])<br><span class="meta">{{ $row['half_day'] === 'am' ? 'Morning' : 'Afternoon' }} half day</span>@endif</td>
                                <td>{{ $row['days'] === null ? '—' : LeaveDesk::days($row['days']) }}</td>
                                <td>
                                    @if ($row['problems'] === [] && $row['warnings'] === [])
                                        <span class="pill pill-green">Ready</span>
                                    @endif
                                    @foreach ($row['problems'] as $problem)
                                        <span class="pill pill-red">Problem</span> {{ $problem }}<br>
                                    @endforeach
                                    @foreach ($row['warnings'] as $warning)
                                        <span class="pill pill-amber">Payroll</span> {{ $warning }}<br>
                                    @endforeach
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($token !== null)
                <form method="POST" action="{{ route('hr.leave-import.save') }}" data-confirm="Import {{ $rowsWord($checked['total']) }} of past leave for {{ $people($checked['people']) }} as approved leave?">
                    @csrf
                    <input type="hidden" name="token" value="{{ $token }}">
                    <button type="submit" class="primary">Import {{ $rowsWord($checked['total']) }}</button>
                    <span class="muted">The checked file is held for 20 minutes.</span>
                </form>
            @endif
        </div>
    @endif

    <div class="card" id="imports">
        <h2>Latest imports</h2>
        @if ($imports->isEmpty())
            <p class="muted">No past leave imported yet.</p>
        @else
            <p class="muted">Undoing an import cancels every request it made that is still approved. The last {{ PastLeave::RECENT }} imports are listed.</p>
            <div class="scroll">
                <table>
                    <thead><tr><th>When</th><th>By</th><th>File</th><th>Requests</th><th>People</th><th>Days</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($imports as $import)
                            <tr>
                                <td>{{ $import->created_at->timezone(\App\Hr\WorkingCalendar::TIMEZONE)->format('j M Y H:i') }}</td>
                                <td>{{ $import->importer?->name ?? '—' }}</td>
                                <td>{{ $import->file_name ?? '—' }}</td>
                                <td>{{ $import->requests }}</td>
                                <td>{{ $import->people }}</td>
                                <td>{{ LeaveDesk::days($import->days) }}</td>
                                <td>
                                    @if ($import->undone_at)
                                        <span class="pill pill-gray">Undone</span> <span class="meta">by {{ $import->undoer?->name ?? '—' }}, {{ $import->undone_at->timezone(\App\Hr\WorkingCalendar::TIMEZONE)->format('j M Y') }}</span>
                                    @else
                                        <span class="pill pill-green">Imported</span>
                                    @endif
                                </td>
                                <td>
                                    @unless ($import->undone_at)
                                        <form method="POST" action="{{ route('hr.leave-import.undo', $import) }}" data-confirm="Undo this import? Its {{ $import->requests }} leave requests will be cancelled.">
                                            @csrf @method('DELETE')
                                            <button type="submit">Undo this import</button>
                                        </form>
                                    @endunless
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</x-layouts.app>
