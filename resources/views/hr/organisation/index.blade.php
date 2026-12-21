@php
    use App\Models\HrCompany;

    $plain = fn (?float $number): string => $number === null ? '—' : rtrim(rtrim(number_format($number, 2), '0'), '.');
    $companyNames = $companies->pluck('name', 'id');
@endphp
<x-layouts.app title="Organisation">
    @include('hr.partials.nav')
    <h1>Organisation</h1>
    @include('hr.organisation.partials.tabs')
    <p class="muted">Your companies and branches, grades and cost centres. To place a person in them, open their file from the People list on <a href="{{ route('hr.index') }}#people">HR Centre</a>.</p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    <div class="card" id="companies">
        <h2>Companies and branches ({{ $companies->count() }})</h2>
        <p class="muted">Each one carries what differs by country: the currency people are paid in, the working week and how leave is counted. People can be placed in a company once it is confirmed.@unless ($groupHr) You see the companies and branches you look after.@endunless</p>
        @if ($companies->isEmpty())
            <p class="muted">{{ $groupHr ? 'No companies yet. Add the first one below.' : 'You do not look after any company yet.' }}</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Name</th><th>Kind</th><th>Belongs to</th><th>Country</th><th>City</th><th>Currency</th><th>Working week</th><th>Leave counted in</th><th>Next employee no.</th><th>People</th><th>Status</th></tr></thead>
                    @foreach ($tree as $country => $rows)
                        <tbody>
                            @php $countryPeople = collect($rows)->sum(fn (array $row): int => (int) ($peopleByCompany[$row['company']->id] ?? 0)); @endphp
                            <tr><th colspan="11" scope="rowgroup">{{ $country }} · {{ count($rows) }} {{ count($rows) === 1 ? 'company or branch' : 'companies and branches' }} · {{ $countryPeople }} {{ $countryPeople === 1 ? 'person' : 'people' }}</th></tr>
                            @foreach ($rows as ['company' => $company, 'depth' => $depth])
                                <tr>
                                    <td @if ($depth > 0) style="padding-left: {{ 0.5 + $depth * 1.25 }}rem" @endif>@if ($depth > 0)<span class="meta" aria-hidden="true">↳ </span>@endif<a href="{{ route('hr.organisation.index', ['company' => $company->id]) }}#company-form">{{ $company->name }}</a></td>
                                    <td>{{ HrCompany::KINDS[$company->kind] ?? $company->kind }}</td>
                                    <td>{{ $companyNames[$company->parent_id] ?? '—' }}</td>
                                    <td>{{ $company->country }}</td>
                                    <td>{{ $company->city ?? '—' }}</td>
                                    <td>{{ $company->currency }}</td>
                                    <td>{{ HrCompany::WORK_PATTERNS[$company->work_pattern] ?? $company->work_pattern }}</td>
                                    <td>{{ HrCompany::LEAVE_COUNTING[$company->leave_counting] ?? $company->leave_counting }}</td>
                                    <td>{{ $company->employee_no_prefix }}{{ str_pad((string) $company->employee_no_next, 4, '0', STR_PAD_LEFT) }}</td>
                                    <td>{{ $peopleByCompany[$company->id] ?? 0 }}</td>
                                    <td>
                                        <span class="pill {{ $company->isConfirmed() ? 'pill-green' : 'pill-amber' }}">{{ HrCompany::STATUSES[$company->status] ?? $company->status }}</span>
                                        @unless ($company->is_active)<span class="pill pill-gray">Not active</span>@endunless
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    @endforeach
                </table>
            </div>
            <p class="meta">Open a name to change it. People counts are active staff.</p>
        @endif

        @if ($editingCompany)
            <details class="hr-action" id="company-form" open>
                <summary>Change {{ $editingCompany->name }}</summary>
                <form method="POST" action="{{ route('hr.organisation.companies.update', $editingCompany) }}">
                    @csrf @method('PUT')
                    @include('hr.organisation.partials.company-fields', ['company' => $editingCompany, 'key' => 'c'.$editingCompany->id, 'groupHr' => $groupHr])
                    <button type="submit" class="primary">Save {{ $editingCompany->name }}</button>
                    <a href="{{ route('hr.organisation.index') }}#companies">Cancel</a>
                </form>
            </details>
        @endif

        @if ($groupHr || $companies->isNotEmpty())
            <details class="hr-action" @if ($companies->isEmpty()) open @endif>
                <summary>{{ $groupHr ? 'Add a company or branch' : 'Add a branch' }}</summary>
                <form method="POST" action="{{ route('hr.organisation.companies.store') }}">
                    @csrf
                    @include('hr.organisation.partials.company-fields', ['company' => null, 'key' => 'new', 'groupHr' => $groupHr])
                    <button type="submit" class="primary">Add</button>
                </form>
            </details>
        @endif
    </div>

    <div class="card" id="grades">
        <h2>Grades ({{ $grades->count() }})</h2>
        <p class="muted">A grade sets the notice period and the annual leave of the people on it. A figure on a person's own file comes first; a grade with no leave figure leaves the company-wide allowance in force.@unless ($groupHr) Grades apply to the whole group, so HR for the whole group changes them.@endunless</p>
        @if ($grades->isEmpty() && ! $groupHr)
            <p class="muted">No grades yet.</p>
        @elseif ($grades->isEmpty())
            <p class="muted">No grades yet.</p>
            <form method="POST" action="{{ route('hr.organisation.grades.standard') }}" class="row">
                @csrf
                <button type="submit" class="primary">Add the standard grades A to K</button>
                <span class="meta">One month's notice for A to E, two for F and G, three for H to K; 25 days of annual leave, 30 for J and K. You can change each one afterwards.</span>
            </form>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Grade</th><th>Name</th><th>Position class</th><th>Band</th><th>Career level</th><th>Notice, months</th><th>Annual leave, days</th><th>Bonus, months</th><th>People</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($grades as $grade)
                            <tr>
                                <td>
                                    @if ($groupHr)
                                        <a href="#grade-{{ $grade->id }}">{{ $grade->code }}</a>
                                    @else
                                        {{ $grade->code }}
                                    @endif
                                </td>
                                <td>{{ $grade->name }}</td>
                                <td>{{ $grade->position_class_from === null ? '—' : $grade->position_class_from.($grade->position_class_to !== null && $grade->position_class_to !== $grade->position_class_from ? ' to '.$grade->position_class_to : '') }}</td>
                                <td>{{ $grade->band ?? '—' }}</td>
                                <td>{{ $grade->career_level ?? '—' }}</td>
                                <td>{{ $grade->notice_months }}</td>
                                <td>{{ $plain($grade->annual_leave_days) }}</td>
                                <td>{{ $plain($grade->bonus_months) }}</td>
                                <td>{{ $peopleByGrade[$grade->id] ?? 0 }}</td>
                                <td><span class="pill {{ $grade->is_active ? 'pill-green' : 'pill-gray' }}">{{ $grade->is_active ? 'Active' : 'Not active' }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($groupHr)
        @foreach ($grades as $grade)
            <details class="hr-action" id="grade-{{ $grade->id }}">
                <summary>Change grade {{ $grade->code }}</summary>
                <form method="POST" action="{{ route('hr.organisation.grades.update', $grade) }}">
                    @csrf @method('PUT')
                    @include('hr.organisation.partials.grade-fields', ['grade' => $grade, 'key' => 'g'.$grade->id])
                    <button type="submit" class="primary">Save grade {{ $grade->code }}</button>
                </form>
            </details>
        @endforeach

        <details class="hr-action">
            <summary>Add a grade</summary>
            <form method="POST" action="{{ route('hr.organisation.grades.store') }}">
                @csrf
                @include('hr.organisation.partials.grade-fields', ['grade' => null, 'key' => 'new'])
                <button type="submit" class="primary">Add grade</button>
            </form>
        </details>
        @endif
    </div>

    <div class="card" id="cost-centres">
        <h2>Cost centres ({{ $costCentres->count() }})</h2>
        @if ($costCentres->isEmpty())
            <p class="muted">No cost centres yet.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Code</th><th>Name</th><th>Company</th><th>Ledger code</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($costCentres as $costCentre)
                            <tr>
                                <td><a href="{{ route('hr.organisation.index', ['cost_centre' => $costCentre->id]) }}#cost-centre-form">{{ $costCentre->code }}</a></td>
                                <td>{{ $costCentre->name }}</td>
                                <td>{{ $companyNames[$costCentre->company_id] ?? 'Whole group' }}</td>
                                <td>{{ $costCentre->gl_code ?? '—' }}</td>
                                <td><span class="pill {{ $costCentre->is_active ? 'pill-green' : 'pill-gray' }}">{{ $costCentre->is_active ? 'Active' : 'Not active' }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($editingCostCentre)
            <details class="hr-action" id="cost-centre-form" open>
                <summary>Change cost centre {{ $editingCostCentre->code }}</summary>
                <form method="POST" action="{{ route('hr.organisation.cost-centres.update', $editingCostCentre) }}">
                    @csrf @method('PUT')
                    @include('hr.organisation.partials.cost-centre-fields', ['costCentre' => $editingCostCentre, 'key' => 'k'.$editingCostCentre->id, 'groupHr' => $groupHr])
                    <button type="submit" class="primary">Save cost centre {{ $editingCostCentre->code }}</button>
                    <a href="{{ route('hr.organisation.index') }}#cost-centres">Cancel</a>
                </form>
            </details>
        @endif

        @if ($groupHr || $companies->isNotEmpty())
            <details class="hr-action">
                <summary>Add a cost centre</summary>
                <form method="POST" action="{{ route('hr.organisation.cost-centres.store') }}">
                    @csrf
                    @include('hr.organisation.partials.cost-centre-fields', ['costCentre' => null, 'key' => 'new', 'groupHr' => $groupHr])
                    <button type="submit" class="primary">Add cost centre</button>
                </form>
            </details>
        @endif
    </div>

    @if ($groupHr)
        @include('hr.organisation.partials.access')
    @endif

    @include('hr.movements.partials.custom-fields')
</x-layouts.app>
