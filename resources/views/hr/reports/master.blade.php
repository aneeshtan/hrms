@php
    use App\Hr\Reports\EmployeeMaster;
    use App\Models\EmployeeProfile;

    $query = array_filter([
        'as_at' => $filter['as_at']->toDateString(),
        'status' => $filter['status'],
        'company_id' => $filter['company_id'],
        'country' => $filter['country'],
        'department_id' => $filter['department_id'],
        'grade_id' => $filter['grade_id'],
        'employment_type' => $filter['employment_type'],
        'sensitive' => $withSensitive ? 1 : null,
    ], fn ($value) => $value !== null && $value !== '');
@endphp
<x-layouts.app title="Employee master">
    @include('hr.partials.nav')
    <h1>Employee master</h1>
    <p class="muted"><a href="{{ route('hr.reports.index') }}">Reports</a> · The employment details of the people you look after, as at a day you choose.</p>


    <div class="card">
        <form method="GET" action="{{ route('hr.reports.master') }}">
            <div class="fields">
                <div class="field">
                    <label for="master-as-at">As at</label>
                    <input id="master-as-at" name="as_at" type="date" value="{{ $filter['as_at']->toDateString() }}">
                </div>
                <div class="field">
                    <label for="master-status">Status on that day</label>
                    <select id="master-status" name="status">
                        @foreach (EmployeeMaster::STATUSES as $key => $label)
                            <option value="{{ $key }}" @selected($filter['status'] === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="master-company">Company</label>
                    <select id="master-company" name="company_id">
                        <option value="">All</option>
                        @foreach ($companies as $company)
                            <option value="{{ $company->id }}" @selected($filter['company_id'] === $company->id)>{{ $company->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="master-country">Country</label>
                    <select id="master-country" name="country">
                        <option value="">All</option>
                        @foreach ($countries as $country)
                            <option value="{{ $country }}" @selected($filter['country'] === $country)>{{ $country }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="master-department">Department</label>
                    <select id="master-department" name="department_id">
                        <option value="">All</option>
                        @foreach ($departments as $id => $name)
                            <option value="{{ $id }}" @selected($filter['department_id'] === $id)>{{ $name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="master-grade">Grade</label>
                    <select id="master-grade" name="grade_id">
                        <option value="">All</option>
                        @foreach ($grades as $grade)
                            <option value="{{ $grade->id }}" @selected($filter['grade_id'] === $grade->id)>{{ $grade->code }} · {{ $grade->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="master-type">Employment type</label>
                    <select id="master-type" name="employment_type">
                        <option value="">All</option>
                        @foreach (EmployeeProfile::EMPLOYMENT_TYPES as $key => $label)
                            <option value="{{ $key }}" @selected($filter['employment_type'] === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <p><label><input type="checkbox" name="sensitive" value="1" @checked($withSensitive)> Include pay and bank details</label></p>
            <p class="muted">Each time the report is run with pay and bank details, your name, the filter and the number of people listed are written to the audit log.</p>
            <button type="submit" class="primary">Show</button>
            <a href="{{ route('hr.reports.master.download', $query + ['format' => 'xlsx']) }}">Download as Excel</a> · <a href="{{ route('hr.reports.master.download', $query) }}">CSV</a>{{ $withSensitive ? ' (with pay and bank details)' : '' }}
        </form>
    </div>

    <div class="card">
        <h2>{{ $total }} {{ $total === 1 ? 'person' : 'people' }} as at {{ $filter['as_at']->format('j M Y') }}</h2>
        @if ($withSensitive)
            <p><span class="pill pill-amber">Pay and bank details are shown</span> <span class="muted">Pay is the monthly amount in force on the day.</span></p>
        @endif
        @if ($total === 0)
            <p class="muted">Nobody matches. Widen the filter or choose another day.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr>@foreach ($columns as $heading)<th>{{ $heading }}</th>@endforeach</tr></thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>@foreach ($columns as $key => $heading)<td>{{ $row[$key] !== '' ? $row[$key] : '—' }}</td>@endforeach</tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($rows->lastPage() > 1)
                <nav class="row" style="gap:10px;justify-content:flex-end" aria-label="Pages">
                    @if ($rows->previousPageUrl())<a href="{{ $rows->previousPageUrl() }}">← Previous</a>@endif
                    <span>Page {{ $rows->currentPage() }} of {{ $rows->lastPage() }}</span>
                    @if ($rows->nextPageUrl())<a href="{{ $rows->nextPageUrl() }}">Next →</a>@endif
                </nav>
            @endif
        @endif
    </div>
</x-layouts.app>
