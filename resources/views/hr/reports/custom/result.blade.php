@php
    use App\Hr\Reports\Builder\Column;
    use App\Hr\Reports\Builder\TableFile;
    use App\Models\HrSavedReport;

    $isOwner = $report !== null && $report->owner_id === auth()->id();
    $title = $report?->name ?? $datasetLabel;
    $cell = function (Column $column, mixed $value): string {
        if ($value === null || $value === '') {
            return '';
        }

        if ($column->type === Column::MONEY && is_numeric($value)) {
            return number_format((float) $value, 2);
        }

        if ($column->type === Column::DATE) {
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);

            return $day === false ? (string) $value : $day->format('j M Y');
        }

        if (is_float($value)) {
            return rtrim(rtrim(number_format($value, 2), '0'), '.');
        }

        return (string) $value;
    };
@endphp
<x-layouts.app :title="$title">
    @include('hr.partials.nav')
    <h1>{{ $title }}</h1>
    @include('hr.reports._tabs', ['current' => 'custom'])

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif
    @if ($errors->any())
        <ul class="errors" role="alert">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    @endif

    <div class="card">
        <p class="muted">
            {{ $datasetLabel }}.
            @if ($report !== null && ! $isOwner) Shared by {{ $report->owner?->name }}. @endif
            The rows are those of the people you may see, as at {{ now()->format('j M Y') }}.
        </p>
        @foreach ($result->notes as $note)
            <p class="muted" role="status">{{ $note }}</p>
        @endforeach

        <div class="hr-report-actions">
            @php
                $download = fn (string $format): string => $report === null
                    ? route('hr.reports.custom.preview.download', ['format' => $format] + $downloadQuery)
                    : route('hr.reports.custom.download', ['hrSavedReport' => $report, 'format' => $format]);
            @endphp
            @foreach (TableFile::FORMATS as $format => $label)
                <a class="pill pill-blue" href="{{ $download($format) }}">Download {{ $label }}</a>
            @endforeach
            @if ($isOwner)
                <a class="pill pill-blue" href="{{ route('hr.reports.custom.edit', $report) }}">Edit</a>
            @endif
            @if ($report !== null)
                <form method="POST" action="{{ route('hr.reports.custom.duplicate', $report) }}">@csrf<button type="submit">Duplicate</button></form>
            @endif
            @if ($isOwner)
                @if ($definition->groupBy !== null || $report->pinned)
                    <form method="POST" action="{{ route('hr.reports.custom.pin', $report) }}">
                        @csrf
                        <input type="hidden" name="pinned" value="{{ $report->pinned ? 0 : 1 }}">
                        <button type="submit">{{ $report->pinned ? 'Take off my dashboard' : 'Pin to my dashboard' }}</button>
                    </form>
                @endif
                <form method="POST" action="{{ route('hr.reports.custom.destroy', $report) }}" data-confirm="Delete this report? Files from its schedule are deleted too.">
                    @csrf @method('DELETE')
                    <button type="submit">Delete</button>
                </form>
            @endif
        </div>

        @if ($result->total === 0)
            <p class="muted">No rows match this report.</p>
        @else
            <p class="muted">
                {{ number_format($result->total) }} {{ $result->grouped ? ($result->total === 1 ? 'group' : 'groups') : ($result->total === 1 ? 'row' : 'rows') }}.
                @if (! $result->grouped && $result->total > count($result->rows)) The first {{ count($result->rows) }} are shown here; the download has them all. @endif
            </p>
            <div class="scroll">
                <table>
                    <thead><tr>@foreach ($result->columns as $column)<th>{{ $column->label }}</th>@endforeach</tr></thead>
                    <tbody>
                        @foreach ($result->rows as $row)
                            <tr>@foreach ($result->columns as $key => $column)<td>{{ $cell($column, $row[$key] ?? null) }}</td>@endforeach</tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    @if ($report === null)
        <div class="card" id="save">
            <h2>Save this report</h2>
            <form method="POST" action="{{ route('hr.reports.custom.store') }}">
                @csrf
                @foreach ($hidden as [$name, $value])
                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                @endforeach
                <div class="fields">
                    <div class="field">
                        <label for="save-name">Name</label>
                        <input id="save-name" name="name" maxlength="120" required value="{{ old('name') }}">
                    </div>
                </div>
                @if ($mayShare)
                    <p><label><input type="checkbox" name="shared" value="1"> Share with HR who look after the same part of the group (each sees their own people)</label></p>
                @endif
                <button type="submit" class="primary">Save</button>
            </form>
        </div>
        <div class="card">
            <h2>Change the report</h2>
            <form method="GET" action="{{ route('hr.reports.custom.preview') }}">
                @include('hr.reports.custom._fields')
                <p><button type="submit">Show the report</button></p>
            </form>
        </div>
    @elseif ($isOwner)
        <div class="card" id="schedule">
            <h2>Schedule</h2>
            <p class="muted">
                @if ($report->isScheduled())
                    {{ $report->scheduleLabel() }}, as {{ TableFile::FORMATS[$report->schedule_format] ?? $report->schedule_format }}.
                    @if ($report->last_run_on) Last run {{ $report->last_run_on->format('j M Y') }}. @endif
                @else
                    Not scheduled.
                @endif
                Each run is made for you, with the people you may see on that day. The file is kept for {{ \App\Models\HrReportFile::KEEP_DAYS }} days under My reports and you get a notice with a link; the data itself is never emailed.
            </p>
            <form method="POST" action="{{ route('hr.reports.custom.schedule', $report) }}">
                @csrf
                <div class="fields">
                    <div class="field">
                        <label for="schedule-frequency">How often</label>
                        <select id="schedule-frequency" name="frequency">
                            <option value="">Not scheduled</option>
                            @foreach (HrSavedReport::FREQUENCIES as $key => $label)
                                <option value="{{ $key }}" @selected($report->schedule_frequency === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="schedule-weekday">Weekly on</label>
                        <select id="schedule-weekday" name="weekday">
                            @foreach (HrSavedReport::WEEKDAYS as $day => $label)
                                <option value="{{ $day }}" @selected($report->schedule_frequency === 'weekly' && $report->schedule_day === $day)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="schedule-month-day">Monthly on day</label>
                        <select id="schedule-month-day" name="month_day">
                            @for ($day = 1; $day <= 28; $day++)
                                <option value="{{ $day }}" @selected($report->schedule_frequency === 'monthly' && $report->schedule_day === $day)>{{ $day }}</option>
                            @endfor
                        </select>
                    </div>
                    <div class="field">
                        <label for="schedule-format">File</label>
                        <select id="schedule-format" name="format">
                            @foreach (TableFile::FORMATS as $key => $label)
                                <option value="{{ $key }}" @selected(($report->schedule_format ?? 'xlsx') === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <button type="submit">Save schedule</button>
            </form>
        </div>
    @endif
</x-layouts.app>
