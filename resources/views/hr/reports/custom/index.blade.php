<x-layouts.app title="My reports">
    @include('hr.partials.nav')
    <h1>Reports</h1>
    @include('hr.reports._tabs', ['current' => 'custom'])

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    <div class="card" id="build">
        <h2>Build a report</h2>
        <p class="muted">Choose what each row is about. You then pick the columns, filters and grouping. Reports only ever show the people you may see.</p>
        <ul class="hr-builder-datasets">
            @foreach ($datasets as $key => $dataset)
                <li>
                    <a href="{{ route('hr.reports.custom.create', ['dataset' => $key]) }}">{{ $dataset->label() }}</a>
                    <p class="muted">{{ $dataset->description() }}</p>
                </li>
            @endforeach
        </ul>
    </div>

    <div class="card" id="saved">
        <h2>My saved reports ({{ $own->count() }})</h2>
        @if ($own->isEmpty())
            <p class="muted">Reports you save are listed here.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Name</th><th>Rows are</th><th>Shared</th><th>On dashboard</th><th>Schedule</th></tr></thead>
                    <tbody>
                        @foreach ($own as $report)
                            <tr>
                                <td><a href="{{ route('hr.reports.custom.show', $report) }}">{{ $report->name }}</a></td>
                                <td>{{ $labels[$report->dataset] ?? $report->dataset }}</td>
                                <td>{{ $report->shared ? 'With HR' : 'Private' }}</td>
                                <td>{{ $report->pinned ? 'Pinned' : '—' }}</td>
                                <td>{{ $report->isScheduled() ? $report->scheduleLabel() : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    @if ($shared->isNotEmpty())
        <div class="card" id="shared">
            <h2>Shared with me ({{ $shared->count() }})</h2>
            <p class="muted">Each shows the people you may see, not the people its author sees.</p>
            <div class="scroll">
                <table>
                    <thead><tr><th>Name</th><th>Rows are</th><th>Shared by</th></tr></thead>
                    <tbody>
                        @foreach ($shared as $report)
                            <tr>
                                <td><a href="{{ route('hr.reports.custom.show', $report) }}">{{ $report->name }}</a></td>
                                <td>{{ $labels[$report->dataset] ?? $report->dataset }}</td>
                                <td>{{ $report->owner?->name }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <div class="card" id="files">
        <h2>Files from scheduled reports</h2>
        @if ($files->isEmpty())
            <p class="muted">When a scheduled report runs, its file is kept here for {{ \App\Models\HrReportFile::KEEP_DAYS }} days and you get a notice in your bell.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Report</th><th>Made</th><th>Rows</th><th>Kept until</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($files as $file)
                            <tr>
                                <td>{{ $file->name }}</td>
                                <td>{{ $file->created_at?->format('j M Y') }}</td>
                                <td>{{ number_format($file->rows) }}@if ($file->truncated) <span class="pill pill-amber">Capped</span>@endif</td>
                                <td>{{ $file->expires_at->format('j M Y') }}</td>
                                <td><a href="{{ route('hr.reports.files.download', $file) }}">Download {{ \App\Hr\Reports\Builder\TableFile::FORMATS[$file->format] ?? $file->format }}</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</x-layouts.app>
