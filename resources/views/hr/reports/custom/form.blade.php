<x-layouts.app :title="$report === null ? 'Build a report' : 'Edit '.$report->name">
    @include('hr.partials.nav')
    <h1>{{ $report === null ? 'Build a report: '.strtolower($dataset->label()) : 'Edit '.$report->name }}</h1>
    @include('hr.reports._tabs', ['current' => 'custom'])

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if ($errors->any())
        <ul class="errors" role="alert">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    @endif

    <div class="card">
        <p class="muted">{{ $dataset->description() }} The rows are always those of the people you may see.</p>
        @if ($report === null)
            <form method="GET" action="{{ route('hr.reports.custom.preview') }}">
                @include('hr.reports.custom._fields')
                <p><button type="submit" class="primary">Show the report</button> <a href="{{ route('hr.reports.custom.index') }}">Choose other data</a></p>
            </form>
        @else
            <form method="POST" action="{{ route('hr.reports.custom.update', $report) }}">
                @csrf @method('PUT')
                <div class="fields">
                    <div class="field">
                        <label for="report-name">Name</label>
                        <input id="report-name" name="name" value="{{ old('name', $report->name) }}" maxlength="120" required>
                    </div>
                </div>
                @if ($mayShare)
                    <p><label><input type="hidden" name="shared" value="0"><input type="checkbox" name="shared" value="1" @checked(old('shared', $report->shared))> Share with HR who look after the same part of the group (each sees their own people)</label></p>
                @endif
                @include('hr.reports.custom._fields')
                <p><button type="submit" class="primary">Save</button> <a href="{{ route('hr.reports.custom.show', $report) }}">Cancel</a></p>
            </form>
        @endif
    </div>
</x-layouts.app>
