{{-- The org chart (App\Hr\Org\OrgChart): reporting lines as a tree. The top level is listed here; the script in
     hr-org-chart.js reads each level below when it is opened, and opens the branch of a person found by name. --}}
<x-layouts.app title="Org chart">
    @include('hr.partials.nav')
    @push('styles')
        <link rel="stylesheet" href="{{ asset('assets/css/hr-org.css') }}?v={{ @filemtime(public_path('assets/css/hr-org.css')) }}">
    @endpush
    <script defer src="{{ asset('assets/js/hr-org-chart.js') }}?v={{ @filemtime(public_path('assets/js/hr-org-chart.js')) }}"></script>

    <div class="hr-head">
        <div>
            <h1>Org chart</h1>
            <p class="muted">
                @if ($seesPart)
                    Who reports to whom in your part of the group. Open a person to see the people below them.
                @else
                    Your own line: your managers up to the top, the colleagues who share your manager, and everyone who reports to you.
                @endif
            </p>
        </div>
    </div>

    <div class="card" data-org-chart data-nodes-url="{{ route('hr.org-chart.nodes') }}" data-find-url="{{ route('hr.org-chart.find') }}" data-company="{{ $companyId }}">
        <form method="GET" action="{{ route('hr.org-chart.index') }}" class="hr-org-tools" data-org-find>
            <div class="fields">
                <div class="field">
                    <label for="org-find">Find a person</label>
                    <input id="org-find" type="search" name="q" autocomplete="off" minlength="2" maxlength="80" placeholder="Type a name" data-org-find-input>
                </div>
                @if ($companies->isNotEmpty())
                    <div class="field">
                        <label for="org-company">Company or branch</label>
                        <select id="org-company" name="company" data-no-search data-org-company>
                            <option value="">All you can see</option>
                            @foreach ($companies as $company)
                                <option value="{{ $company->id }}" @selected($companyId === $company->id)>{{ $company->name }} ({{ $company->country }})</option>
                            @endforeach
                        </select>
                    </div>
                @endif
            </div>
            <button type="submit">Show</button>
        </form>
        <ul class="hr-org-found" data-org-found hidden></ul>
        <p class="meta" role="status" data-org-status></p>

        @if ($top['nodes'] === [])
            <p class="muted">Nobody to show yet. Reporting lines are set on each person's file.</p>
        @else
            <ul class="hr-org-tree" role="tree" aria-label="Org chart">
                @foreach ($top['nodes'] as $node)
                    @include('hr.org-chart.partials.node', ['node' => $node])
                @endforeach
            </ul>
            @if ($top['more'] > 0)
                <p class="meta">{{ $top['more'] }} more at the top level. Find them by name, or choose a company.</p>
            @endif
        @endif
        <p class="meta">Counts are of the people who report to each person: directly, and in all below them. Nothing about pay is shown here.</p>
    </div>
</x-layouts.app>
