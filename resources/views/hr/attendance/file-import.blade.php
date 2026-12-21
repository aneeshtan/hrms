@php
    use App\Hr\Attendance\AttendanceFileImport;
@endphp
<x-layouts.app title="Import an attendance file">
    @include('hr.partials.nav')
    <h1>Import an attendance file</h1>
    <p class="muted">For time clocks other than the door scanner. Choose the company, say which columns hold what, and upload the CSV file. You see what would be saved, with any rows that cannot be read, before anything is saved. Your choice of columns is kept for the company's next file. <a href="{{ route('hr.attendance.index') }}">Back to Attendance</a></p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif
    @if ($errors->any())
        <ul class="errors" role="alert">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    @endif

    <div class="card" id="upload">
        <h2>The file and its columns</h2>
        <form method="POST" action="{{ route('hr.attendance.file-import.preview') }}" enctype="multipart/form-data">
            @csrf
            <div class="fields">
                <div class="field">
                    <label for="file-company">Company</label>
                    <select id="file-company" name="company_id" required>
                        @foreach ($companies as $option)<option value="{{ $option->id }}" @selected($option->id === $company->id)>{{ $option->name }}</option>@endforeach
                    </select>
                </div>
                <div class="field"><label for="file-file">CSV file</label><input id="file-file" type="file" name="file" accept=".csv,.txt" required></div>
            </div>
            <h3>Who and when</h3>
            <div class="fields">
                <div class="field"><label for="map-person">Column naming the person</label><input id="map-person" name="mapping[person_column]" value="{{ $mapping['person_column'] }}" maxlength="60" required></div>
                <div class="field">
                    <label for="map-key">It holds their</label>
                    <select id="map-key" name="mapping[person_key]">
                        @foreach (AttendanceFileImport::PERSON_KEYS as $key => $keyLabel)<option value="{{ $key }}" @selected($mapping['person_key'] === $key)>{{ $keyLabel }}</option>@endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="map-format">Dates are written</label>
                    <select id="map-format" name="mapping[date_format]">
                        @foreach (AttendanceFileImport::DATE_FORMATS as $format => $formatLabel)<option value="{{ $format }}" @selected($mapping['date_format'] === $format)>{{ $formatLabel }}</option>@endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="map-mode">Times are in</label>
                    <select id="map-mode" name="mapping[mode]">
                        @foreach (AttendanceFileImport::MODES as $mode => $modeLabel)<option value="{{ $mode }}" @selected($mapping['mode'] === $mode)>{{ $modeLabel }}</option>@endforeach
                    </select>
                </div>
            </div>
            <h3>With an In and an Out column</h3>
            <div class="fields">
                <div class="field"><label for="map-date">Date column</label><input id="map-date" name="mapping[date_column]" value="{{ $mapping['date_column'] }}" maxlength="60"></div>
                <div class="field"><label for="map-in">In column</label><input id="map-in" name="mapping[in_column]" value="{{ $mapping['in_column'] }}" maxlength="60"></div>
                <div class="field"><label for="map-out">Out column</label><input id="map-out" name="mapping[out_column]" value="{{ $mapping['out_column'] }}" maxlength="60"></div>
            </div>
            <h3>With one time column and a direction</h3>
            <div class="fields">
                <div class="field"><label for="map-time">Date and time column</label><input id="map-time" name="mapping[time_column]" value="{{ $mapping['time_column'] }}" maxlength="60"></div>
                <div class="field"><label for="map-direction">Direction column</label><input id="map-direction" name="mapping[direction_column]" value="{{ $mapping['direction_column'] }}" maxlength="60"></div>
                <div class="field"><label for="map-in-word">Word for in</label><input id="map-in-word" name="mapping[in_word]" value="{{ $mapping['in_word'] }}" maxlength="60"></div>
                <div class="field"><label for="map-out-word">Word for out</label><input id="map-out-word" name="mapping[out_word]" value="{{ $mapping['out_word'] }}" maxlength="60"></div>
            </div>
            <button type="submit" class="primary">Preview</button>
        </form>
    </div>

    @if ($preview !== null)
        <div class="card" id="preview">
            <h2>Preview of {{ $fileName }}</h2>
            <p>{{ $preview['read'] }} rows read · {{ count($preview['days']) }} days to save · {{ count($preview['errors']) }} rows that cannot be read.</p>
            @if ($preview['errors'] !== [])
                <h3>Rows that cannot be read</h3>
                <ul>
                    @foreach (array_slice($preview['errors'], 0, 100) as $error)<li>Line {{ $error['line'] }}: {{ $error['message'] }}</li>@endforeach
                </ul>
                @if (count($preview['errors']) > 100)<p class="meta">And {{ count($preview['errors']) - 100 }} more.</p>@endif
            @endif
            @if ($preview['days'] !== [])
                <div class="scroll">
                    <table>
                        <thead><tr><th>Person</th><th>Day</th><th>In</th><th>Out</th></tr></thead>
                        <tbody>
                            @foreach (array_slice($preview['days'], 0, 300) as $day)
                                <tr><td>{{ $day['name'] }}</td><td>{{ $day['date'] }}</td><td>{{ $day['in'] ? substr($day['in'], 0, 5) : '—' }}</td><td>{{ $day['out'] ? substr($day['out'], 0, 5) : '—' }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if (count($preview['days']) > 300)<p class="meta">And {{ count($preview['days']) - 300 }} more days.</p>@endif
                <form method="POST" action="{{ route('hr.attendance.file-import.store') }}">
                    @csrf
                    <input type="hidden" name="token" value="{{ $token }}">
                    <button type="submit" class="primary">Save these days</button>
                </form>
                <p class="meta">Saving the same file again changes nothing. Where the door scanner or a phone clock-in saw an earlier In or a later Out, that time is kept.</p>
            @endif
        </div>
    @endif

    @if ($recent->isNotEmpty())
        <div class="card">
            <h2>Your recent files</h2>
            <ul>
                @foreach ($recent as $import)
                    <li>{{ $import->file_name }}, {{ $import->created_at?->format('j M Y H:i') }}: {{ $import->rows_created }} added, {{ $import->rows_updated }} changed, {{ $import->rows_unchanged }} unchanged, {{ $import->rows_rejected }} not read.</li>
                @endforeach
            </ul>
        </div>
    @endif
</x-layouts.app>
