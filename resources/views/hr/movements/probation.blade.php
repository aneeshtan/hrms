{{-- Movements, Probation (App\Hr\Probation\Probations): the probations HR looks after that end in the next 30 days or
     have passed with no decision, where each one's review stands, and the longest probation per company. --}}
@php use App\Models\HrProbationReview; @endphp
<x-layouts.app title="Probation">
    @include('hr.partials.nav')
    <h1>Movements</h1>
    @include('hr.movements.partials.tabs')
    <p class="muted">As a probation nears its end the manager recommends confirming, extending or not confirming it, and someone else in HR approves. Confirmations and extensions reach the staff file at once; "do not confirm" leads to the exit, prepared on Resignation and exit.</p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error') || $errors->any())
        <ul class="errors" role="alert">
            @if (session('hr_error'))<li>{{ session('hr_error') }}</li>@endif
            @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    @endif

    <div class="card" id="due">
        <h2>Ending in the next 30 days or overdue ({{ $due->count() }})</h2>
        @if ($due->isEmpty())
            <p class="muted">No probation ends in the next 30 days, and none is waiting past its end.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Person</th><th>Company</th><th>Manager</th><th>Ends</th><th>Decision</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($due as $row)
                            @php $profile = $row['profile']; $review = $row['review']; @endphp
                            <tr>
                                <td><a href="{{ route('hr.people.file', $profile->user_id) }}">{{ $profile->user?->name }}</a>@if ($profile->probation_outcome === 'extended') <span class="pill pill-blue">Extended</span>@endif</td>
                                <td>{{ $profile->company?->name ?? '—' }}</td>
                                <td>{{ $profile->user?->reportsTo?->name ?? 'None: HR recommends' }}</td>
                                <td>
                                    {{ $profile->probation_ends_on->format('j M Y') }}
                                    @if ($row['days'] < 0)
                                        <span class="pill pill-red">Overdue {{ abs($row['days']) }} {{ abs($row['days']) === 1 ? 'day' : 'days' }}</span>
                                    @else
                                        <span class="meta">in {{ $row['days'] }} {{ $row['days'] === 1 ? 'day' : 'days' }}</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($review === null)
                                        <span class="pill pill-gray">Not started</span>
                                    @elseif ($review->status === HrProbationReview::WAITING_HR)
                                        <span class="pill pill-amber">{{ HrProbationReview::RECOMMENDATIONS[$review->recommendation] }}: waiting for HR</span>
                                    @else
                                        <span class="pill pill-blue">Waiting for the manager</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($review === null)
                                        <form method="POST" action="{{ route('hr.movements.probation.start', $profile->user_id) }}">
                                            @csrf
                                            <button type="submit">Ask for a recommendation</button>
                                        </form>
                                    @else
                                        <a href="{{ route('hr.movements.probation.show', $review) }}">Open</a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    @if ($companies->isNotEmpty())
        <div class="card" id="rules">
            <h2>Longest probation</h2>
            <p class="muted">An extension can never take a probation past this, counted from the joining date. A branch with no figure takes its company's; with none set it is {{ \App\Hr\Probation\ProbationRules::DEFAULT_MAX_MONTHS }} months, the longest the UAE allows. Check the law of each country before you change it.</p>
            <div class="scroll">
                <table>
                    <thead><tr><th>Company or branch</th><th class="hr-num">Months</th><th>Change</th></tr></thead>
                    <tbody>
                        @foreach ($companies as $company)
                            <tr>
                                <td>{{ $company->name }}</td>
                                <td class="hr-num">{{ $maxMonths[$company->id] }}@if (! isset($saved[$company->id])) <span class="meta">(inherited)</span>@endif</td>
                                <td>
                                    <form method="POST" action="{{ route('hr.movements.probation.rules') }}" class="hr-inline-form">
                                        @csrf @method('PUT')
                                        <input type="hidden" name="company_id" value="{{ $company->id }}">
                                        <input id="probation-max-{{ $company->id }}" aria-label="Months for {{ $company->name }}" name="months" type="number" min="1" max="12" value="{{ $saved[$company->id] ?? '' }}" placeholder="Inherit">
                                        <button type="submit">Save</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</x-layouts.app>
