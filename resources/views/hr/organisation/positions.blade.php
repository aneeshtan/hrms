{{-- Organisation, Positions (App\Hr\Org\Positions): budget against people by company and department, the positions
     with who fills each and their vacancies, and the forms to add or change one. --}}
@php
    use App\Hr\Org\Positions;
    use App\Models\HrPosition;

    $pill = [HrPosition::OPEN => 'pill-blue', HrPosition::FILLED => 'pill-green', HrPosition::FROZEN => 'pill-amber', HrPosition::CLOSED => 'pill-gray'];
@endphp
<x-layouts.app title="Positions">
    @include('hr.partials.nav')
    <h1>Organisation</h1>
    @include('hr.organisation.partials.tabs')
    <p class="muted">Positions are budgeted seats: how many people each company and department is meant to have, who fills each seat and which are free. They are optional; a company that keeps none sees no change anywhere else.</p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error') || $errors->any())
        <ul class="errors" role="alert">
            @if (session('hr_error'))<li>{{ session('hr_error') }}</li>@endif
            @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    @endif

    <div class="card" id="budget">
        <h2>Budget and people</h2>
        @if ($summary === [])
            <p class="muted">No positions yet. Add the first one below.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Company or branch</th><th>Department</th><th class="hr-num">Positions</th><th class="hr-num">Budgeted</th><th class="hr-num">Filled</th><th class="hr-num">Vacant</th><th class="hr-num">Frozen</th></tr></thead>
                    <tbody>
                        @foreach ($summary as $row)
                            <tr>
                                <td>{{ $row['company'] }}</td>
                                <td>{{ $row['department'] }}</td>
                                <td class="hr-num">{{ $row['positions'] }}</td>
                                <td class="hr-num">{{ $row['budget'] }}</td>
                                <td class="hr-num">{{ $row['filled'] }}</td>
                                <td class="hr-num">{{ $row['vacant'] }}</td>
                                <td class="hr-num">{{ $row['frozen'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <th scope="row" colspan="2">All</th>
                            @foreach (['positions', 'budget', 'filled', 'vacant', 'frozen'] as $column)
                                <td class="hr-num"><strong>{{ array_sum(array_column($summary, $column)) }}</strong></td>
                            @endforeach
                        </tr>
                    </tfoot>
                </table>
            </div>
            <p class="meta">Closed positions are left out. A seat is filled while the person's account is active and their last working day has not passed. Frozen seats are budgeted but not to be filled.</p>
        @endif
    </div>

    @if ($open)
        @php
            $openShown = Positions::shownStatus($open, $openFilled);
            $openVacant = max(0, $open->headcount - $openFilled);
        @endphp
        <div class="card" id="position">
            <h2>{{ $open->title }}</h2>
            <p>
                <span class="pill {{ $pill[$openShown] ?? 'pill-gray' }}">{{ HrPosition::SHOWN_STATUSES[$openShown] ?? $openShown }}</span>
                {{ $open->company?->name }}@if ($open->department) · {{ $open->department->name }}@endif @if ($open->grade) · Grade {{ $open->grade->code }}@endif
                @if ($open->reportsTo) · Reports to <a href="{{ route('hr.organisation.positions.index', ['position' => $open->reportsTo->id]) }}#position">{{ $open->reportsTo->title }}</a>@endif
            </p>
            <p>Budgeted for {{ $open->headcount }}, filled by {{ $openFilled }}, {{ $openVacant }} {{ $openVacant === 1 ? 'vacancy' : 'vacancies' }}.@if ($open->starts_on || $open->ends_on) In force {{ $open->starts_on ? 'from '.$open->starts_on->format('j M Y') : '' }}{{ $open->ends_on ? ' until '.$open->ends_on->format('j M Y') : '' }}.@endif</p>
            <h3>Who fills it</h3>
            @if ($openHolders->isEmpty())
                <p class="muted">Nobody yet. Put a person in it from their staff file, or hire for it.</p>
            @else
                <ul>
                    @foreach ($openHolders as $holder)
                        <li><a href="{{ route('hr.people.file', $holder) }}#position">{{ $holder->name }}</a>@if ($holder->employeeProfile?->left_on) <span class="meta">leaving on {{ $holder->employeeProfile->left_on->format('j M Y') }}</span>@endif</li>
                    @endforeach
                </ul>
            @endif
            <h3>Hiring</h3>
            @if ($openRequisitions->isNotEmpty())
                <ul>
                    @foreach ($openRequisitions as $requisition)
                        <li><a href="{{ route('hr.hiring.requisitions.show', $requisition) }}">{{ $requisition->title }}</a> · {{ $requisition->statusLabel() }} · {{ $requisition->headcount }}</li>
                    @endforeach
                </ul>
            @endif
            <p class="meta">{{ $openFreeForHiring }} {{ $openFreeForHiring === 1 ? 'seat is' : 'seats are' }} free for a new requisition. Raise one on <a href="{{ route('hr.hiring.index') }}#raise">Hiring</a> and choose this position.</p>

            <details class="hr-action" id="position-form" @if (session('hr_error')) open @endif>
                <summary>Change {{ $open->title }}</summary>
                <form method="POST" action="{{ route('hr.organisation.positions.update', $open) }}">
                    @csrf @method('PUT')
                    @include('hr.organisation.partials.position-fields', ['position' => $open, 'key' => 'p'.$open->id])
                    <button type="submit" class="primary">Save</button>
                    <a href="{{ route('hr.organisation.positions.index') }}">Close</a>
                </form>
            </details>
        </div>
    @endif

    <div class="card" id="positions">
        <h2>Positions ({{ $positions->total() }})</h2>
        <form method="GET" action="{{ route('hr.organisation.positions.index') }}#positions" class="row">
            <label for="pos-filter-company">Company</label>
            <select id="pos-filter-company" name="company" data-no-search>
                <option value="">All</option>
                @foreach ($companies as $company)
                    <option value="{{ $company->id }}" @selected($companyId === $company->id)>{{ $company->name }}</option>
                @endforeach
            </select>
            <label for="pos-filter-status">Status</label>
            <select id="pos-filter-status" name="status" data-no-search>
                <option value="">All</option>
                @foreach (HrPosition::SHOWN_STATUSES as $key => $label)
                    <option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>
                @endforeach
            </select>
            <button type="submit">Show</button>
        </form>
        @if ($positions->isEmpty())
            <p class="muted">No positions to show.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Position</th><th>Company or branch</th><th>Department</th><th>Grade</th><th>Reports to</th><th class="hr-num">Budgeted</th><th class="hr-num">Filled</th><th class="hr-num">Vacant</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($positions as $position)
                            @php
                                $people = $filled[$position->id] ?? 0;
                                $shown = Positions::shownStatus($position, $people);
                            @endphp
                            <tr>
                                <td><a href="{{ route('hr.organisation.positions.index', ['position' => $position->id]) }}#position">{{ $position->title }}</a></td>
                                <td>{{ $position->company?->name }}</td>
                                <td>{{ $position->department?->name ?? '—' }}</td>
                                <td>{{ $position->grade?->code ?? '—' }}</td>
                                <td>{{ $position->reportsTo?->title ?? '—' }}</td>
                                <td class="hr-num">{{ $position->headcount }}</td>
                                <td class="hr-num">{{ $people }}</td>
                                <td class="hr-num">{{ max(0, $position->headcount - $people) }}</td>
                                <td><span class="pill {{ $pill[$shown] ?? 'pill-gray' }}">{{ HrPosition::SHOWN_STATUSES[$shown] ?? $shown }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $positions->links() }}
        @endif

        @if ($companies->isNotEmpty())
            <details class="hr-action" @if ($positions->isEmpty() && $status === null && $companyId === null) open @endif>
                <summary>Add a position</summary>
                <form method="POST" action="{{ route('hr.organisation.positions.store') }}">
                    @csrf
                    @include('hr.organisation.partials.position-fields', ['position' => null, 'key' => 'new'])
                    <button type="submit" class="primary">Add</button>
                </form>
            </details>
        @endif
    </div>
</x-layouts.app>
