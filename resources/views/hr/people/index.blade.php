@php
    use App\Hr\People\Directory;

    $exportQuery = array_filter(request()->query(), fn ($value, $key) => $key !== 'page' && is_string($value) && $value !== '', ARRAY_FILTER_USE_BOTH);
    $statusPill = ['Left' => 'pill-gray', 'Leaving' => 'pill-amber', 'On probation' => 'pill-blue', 'On staff' => 'pill-green'];
@endphp
<x-layouts.app title="People directory">
    @include('hr.partials.nav')
    <h1>People directory</h1>
    <p class="muted">
        {{ $wholeGroup ? 'Everyone in the group.' : 'The people of the companies and branches you look after.' }}
        @unless ($canEdit) You can read these people's files; changes are made by their HR. @endunless
    </p>

    <div class="card">
        <form method="GET" action="{{ route('hr.people.index') }}" class="hr-directory-filters">
            <div class="fields">
                <div class="field">
                    <label for="people-q">Name, email or employee no.</label>
                    <input id="people-q" name="q" type="search" value="{{ $filters['q'] }}" autocomplete="off">
                </div>
                <div class="field">
                    <label for="people-status">Status</label>
                    <select id="people-status" name="status" data-no-search>
                        @foreach (Directory::STATUSES + Directory::REPORT_LISTS as $key => $label)
                            <option value="{{ $key }}" @selected($filters['status'] === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                @if ($companies->isNotEmpty())
                    <div class="field">
                        <label for="people-country">Country</label>
                        <select id="people-country" name="country" data-no-search>
                            <option value="">All</option>
                            @foreach ($countries as $country)
                                <option value="{{ $country }}" @selected($filters['country'] === $country)>{{ $country }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="people-company">Company or branch</label>
                        <select id="people-company" name="company_id">
                            <option value="">All</option>
                            @foreach ($companies as $company)
                                <option value="{{ $company->id }}" @selected($filters['company_id'] === $company->id)>{{ $company->name }}{{ $company->kind === 'branch' ? ' (branch)' : '' }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div class="field">
                    <label for="people-department">Department</label>
                    <select id="people-department" name="department_id">
                        <option value="">All</option>
                        @foreach ($departments as $id => $name)
                            <option value="{{ $id }}" @selected($filters['department_id'] === $id)>{{ $name }}</option>
                        @endforeach
                    </select>
                </div>
                @if ($grades->isNotEmpty())
                    <div class="field">
                        <label for="people-grade">Grade</label>
                        <select id="people-grade" name="grade_id">
                            <option value="">All</option>
                            @foreach ($grades as $grade)
                                <option value="{{ $grade->id }}" @selected($filters['grade_id'] === $grade->id)>{{ $grade->code }} · {{ $grade->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div class="field">
                    <label for="people-type">Employment type</label>
                    <select id="people-type" name="employment_type" data-no-search>
                        <option value="">All</option>
                        @foreach ($employmentTypes as $key => $label)
                            <option value="{{ $key }}" @selected($filters['employment_type'] === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    @include('hr.partials.person-picker', ['name' => 'manager_id', 'id' => 'people-manager', 'label' => 'Reports to', 'value' => $filters['manager_id'], 'valueName' => $manager ?? '', 'scope' => 'all', 'placeholder' => 'Anyone'])
                </div>
                <div class="field">
                    <label for="people-sort">Sort by</label>
                    <select id="people-sort" name="sort" data-no-search>
                        @foreach (Directory::SORTS as $key => $label)
                            <option value="{{ $key }}" @selected($filters['sort'] === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="row">
                <button type="submit" class="primary">Show</button>
                <a href="{{ route('hr.people.index') }}">Clear</a>
                <a href="{{ route('hr.people.export', $exportQuery) }}">Download these as CSV</a>
            </div>
        </form>
    </div>

    <div class="card" id="directory">
        <h2>{{ number_format($people->total()) }} {{ $people->total() === 1 ? 'person' : 'people' }}</h2>
        @if ($people->isEmpty())
            <p class="muted">Nobody matches. Try part of a name, or clear the filters.</p>
        @else
            <div class="scroll" data-no-find>
                <table class="hr-people-table hrc-no-export">
                    <thead><tr><th>Name</th><th>Employee no.</th><th>Designation</th><th>Company</th><th>Country</th><th>Department</th><th>Manager</th><th>Joined</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($people as $member)
                            @php $file = $member->employeeProfile; $status = Directory::statusOf($member); @endphp
                            <tr data-directory-row>
                                <td style="min-width:170px">
                                    <a href="{{ route('hr.people.file', $member) }}">{{ $member->name }}</a>
                                    @if ($canEdit)<br><a class="meta" href="{{ route('hr.index', ['person' => $member->id]) }}#person-{{ $member->id }}">Leave, checklists and documents</a>@endif
                                </td>
                                <td>{{ $file?->employee_no ?? '—' }}</td>
                                <td>{{ $file?->designation ?: '—' }}</td>
                                <td>{{ $file?->company?->name ?? '—' }}</td>
                                <td>{{ $file?->company?->country ?? '—' }}</td>
                                <td>{{ $member->department?->name ?? '—' }}</td>
                                <td>{{ $member->reportsTo?->name ?? '—' }}</td>
                                <td>{{ Directory::joinedOn($member)?->format('j M Y') ?? '—' }}</td>
                                <td><span class="pill {{ $statusPill[$status] ?? 'pill-gray' }}">{{ $status }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($people->lastPage() > 1)
                <nav class="hr-pager" aria-label="Pages">
                    @if ($people->previousPageUrl())<a href="{{ $people->previousPageUrl() }}" rel="prev">← Previous</a>@endif
                    <span>Page {{ $people->currentPage() }} of {{ $people->lastPage() }}</span>
                    @if ($people->nextPageUrl())<a href="{{ $people->nextPageUrl() }}" rel="next">Next →</a>@endif
                </nav>
            @endif
        @endif
    </div>
</x-layouts.app>
