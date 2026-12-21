@php
    use App\Hr\Helpdesk\ServiceClock;
    use App\Models\HrRequest;

    $categoryRows = old('categories', array_merge($categories, array_fill(0, 3, ['key' => '', 'label' => '', 'handler' => 'hr', 'response_hours' => '', 'resolution_days' => '', 'confidential' => false])));
@endphp
<x-layouts.app title="HR requests">
    @include('hr.partials.nav')
    <h1>HR requests</h1>
    <p class="muted">Ask HR or IT a question, report a problem, or resign. Only you and the people who handle a request see it.</p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    @php
        $exitWaiting = app(\App\Hr\Exits\ExitOverview::class)->waitingCount(auth()->user());
        $requestTabs = array_filter([
            'tab-raise' => ['Raise a request', null],
            'tab-mine' => ['My requests', $mine->whereIn('status', HrRequest::ACTIVE)->count() ?: null],
            'tab-exit' => ['Resignation & exit', $exitWaiting ?: null],
            'tab-queue' => $handles ? ['Requests to handle', $queue->total() ?: null] : null,
            'tab-categories' => $managesGroup ? ['Categories', null] : null,
        ]);
    @endphp
    <div class="hr-tabs" data-hr-tabs data-hr-start="{{ $startTab ?? (old('categories') ? 'tab-categories' : '') }}">
        <div class="hr-tablist" aria-label="HR requests sections">
            @foreach ($requestTabs as $tabId => [$tabLabel, $tabCount])
                @if ($tabId === 'tab-queue')<span class="hr-tab-divider" aria-hidden="true">Desk</span>@endif
                <a href="#{{ $tabId }}" class="hr-tab" data-tab="{{ $tabId }}">{{ $tabLabel }}@if ($tabCount)<span class="hr-tab-count">{{ $tabCount }}</span>@endif</a>
            @endforeach
        </div>

    <section class="hr-panel" id="tab-raise" aria-label="Raise a request">
    <div class="card" id="raise">
        <h2>Raise a request</h2>
        <form method="POST" action="{{ route('hr.requests.store') }}">
            @csrf
            <div class="fields">
                <div class="field">
                    <label for="request-category">What it is about</label>
                    <select id="request-category" name="category" required>
                        <option value="">Choose…</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category['key'] }}" @selected(old('category') === $category['key'])>{{ $category['label'] }}{{ $category['confidential'] ? ' (confidential, HR only)' : '' }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field"><label for="request-subject">Subject</label><input id="request-subject" name="subject" maxlength="160" required value="{{ old('subject') }}" placeholder="One line that says what you need"></div>
            </div>
            <div class="field">
                <label for="request-details">Details</label>
                <textarea id="request-details" name="details" rows="5" maxlength="5000" required class="hrc-input" style="width:100%" placeholder="What happened, what you need and by when.">{{ old('details') }}</textarea>
            </div>
            <button type="submit" class="primary">Send request</button>
        </form>
        <details style="margin-top:10px">
            <summary>How quickly each kind of request is answered</summary>
            <div class="scroll">
                <table>
                    <thead><tr><th>Category</th><th>Handled by</th><th>First reply within</th><th>Resolved within</th></tr></thead>
                    <tbody>
                        @foreach ($categories as $category)
                            <tr>
                                <td>{{ $category['label'] }}@if ($category['confidential']) <span class="pill pill-gray">Confidential</span>@endif</td>
                                <td>{{ $category['handler'] === 'it' ? 'IT' : 'HR' }}</td>
                                <td>{{ $category['response_hours'] }} working {{ $category['response_hours'] === 1 ? 'hour' : 'hours' }}</td>
                                <td>{{ $category['resolution_days'] }} working {{ $category['resolution_days'] === 1 ? 'day' : 'days' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="muted">Working hours are 09:00 to 18:00 Dubai time, Monday to Friday, less the public holidays on the office calendar. Time a request spends waiting for you is not counted.</p>
        </details>
    </div>

    </section>

    <section class="hr-panel" id="tab-mine" aria-label="My requests">
    <div class="card" id="mine">
        <h2>My requests ({{ $mine->count() }})</h2>
        @if ($mine->isEmpty())
            <p class="muted">You have not raised a request yet.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Request</th><th>Category</th><th>Raised</th><th>Status</th><th>Target</th><th>With</th></tr></thead>
                    <tbody>
                        @foreach ($mine as $item)
                            @php $standing = $clock->standing($item, $now); @endphp
                            <tr>
                                <td><a href="{{ route('hr.requests.show', $item) }}">{{ $item->subject }}</a></td>
                                <td>{{ $item->category_label }}</td>
                                <td>{{ ServiceClock::moment($item->created_at) }}</td>
                                <td><span class="pill {{ $item->statusPill() }}">{{ $item->status === HrRequest::WAITING ? 'Waiting for you' : $item->statusLabel() }}</span></td>
                                <td><span class="pill {{ $standing['pill'] }}">{{ $standing['label'] }}</span></td>
                                <td>{{ $item->assignee?->name ?? ($item->queue === 'it' ? 'IT' : 'HR') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    </section>

    @if ($handles)
        <section class="hr-panel" id="tab-queue" aria-label="Requests to handle">
        <div class="card" id="queue">
            <h2>Requests to handle ({{ $queue->total() }})</h2>
            <p class="muted">
                {{ $summary['month'] }}: {{ $summary['raised'] }} raised, {{ $summary['resolved'] }} resolved,
                {{ $summary['on_time_share'] === null ? 'none resolved yet to measure against the target' : $summary['on_time_share'].'% resolved on time' }},
                {{ $summary['median_response_hours'] === null ? 'no first reply yet' : 'median first reply in '.$summary['median_response_hours'].' working hours' }}.
            </p>
            <form method="GET" action="{{ route('hr.requests.index') }}#queue" class="row" style="gap:8px;flex-wrap:wrap;align-items:flex-end">
                <div class="field">
                    <label for="filter-status">Status</label>
                    <select id="filter-status" name="status">
                        <option value="">Not yet resolved</option>
                        @foreach (HrRequest::STATUSES as $value => $label)
                            <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>
                        @endforeach
                        <option value="all" @selected($filters['status'] === 'all')>All</option>
                    </select>
                </div>
                <div class="field">
                    <label for="filter-category">Category</label>
                    <select id="filter-category" name="category">
                        <option value="">Any</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category['key'] }}" @selected($filters['category'] === $category['key'])>{{ $category['label'] }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="filter-assigned">Assigned to</label>
                    <select id="filter-assigned" name="assigned">
                        <option value="">Anyone</option>
                        <option value="mine" @selected($filters['assigned'] === 'mine')>Me</option>
                        <option value="unassigned" @selected($filters['assigned'] === 'unassigned')>Nobody yet</option>
                    </select>
                </div>
                <label style="display:flex;gap:6px;align-items:center"><input type="checkbox" name="late" value="1" @checked($filters['late'])> Late only</label>
                <button type="submit">Show</button>
            </form>
            @if ($queue->isEmpty())
                <p class="muted">No request matches.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Request</th><th>From</th><th>Category</th><th>Raised</th><th>Status</th><th>Target</th><th>Assigned to</th></tr></thead>
                        <tbody>
                            @foreach ($queue as $item)
                                @php $standing = $clock->standing($item, $now); @endphp
                                <tr>
                                    <td><a href="{{ route('hr.requests.show', $item) }}">{{ $item->subject }}</a>@if ($item->confidential) <span class="pill pill-gray">Confidential</span>@endif</td>
                                    <td>{{ $item->user?->name ?? '—' }}</td>
                                    <td>{{ $item->category_label }}</td>
                                    <td>{{ ServiceClock::moment($item->created_at) }}</td>
                                    <td><span class="pill {{ $item->statusPill() }}">{{ $item->statusLabel() }}</span></td>
                                    <td><span class="pill {{ $standing['pill'] }}">{{ $standing['label'] }}</span>@if ($standing['note'] !== '')<br><span class="meta">{{ $standing['note'] }}</span>@endif</td>
                                    <td>{{ $item->assignee?->name ?? 'Nobody yet' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($queue->lastPage() > 1)
                    <nav class="row" style="gap:10px;justify-content:flex-end" aria-label="Pages">
                        @if ($queue->previousPageUrl())<a href="{{ $queue->previousPageUrl() }}#queue">← Previous</a>@endif
                        <span>Page {{ $queue->currentPage() }} of {{ $queue->lastPage() }}</span>
                        @if ($queue->nextPageUrl())<a href="{{ $queue->nextPageUrl() }}#queue">Next →</a>@endif
                    </nav>
                @endif
            @endif
        </div>
        </section>
    @endif

    @if ($managesGroup)
        <section class="hr-panel" id="tab-categories" aria-label="Categories">
        <div class="card" id="categories">
            <details open>
                <summary>Categories and service targets</summary>
                <p class="muted">Each category goes to HR or to IT (the system administrators). A confidential category always goes to HR. Clear a name to remove its row; fill an empty row to add one. Requests already raised keep the targets they were raised with.</p>
                <form method="POST" action="{{ route('hr.requests.categories') }}">
                    @csrf @method('PUT')
                    <div class="scroll">
                        <table>
                            <thead><tr><th>Category</th><th>Handled by</th><th>First reply (working hours)</th><th>Resolved (working days)</th><th>Confidential</th></tr></thead>
                            <tbody>
                                @foreach ($categoryRows as $index => $row)
                                    <tr>
                                        <td>
                                            <input type="hidden" name="categories[{{ $index }}][key]" value="{{ $row['key'] ?? '' }}">
                                            <label class="hrc-sr-only" for="category-label-{{ $index }}">Category name</label>
                                            <input id="category-label-{{ $index }}" name="categories[{{ $index }}][label]" maxlength="80" value="{{ $row['label'] ?? '' }}" placeholder="New category">
                                        </td>
                                        <td>
                                            <label class="hrc-sr-only" for="category-handler-{{ $index }}">Handled by</label>
                                            <select id="category-handler-{{ $index }}" name="categories[{{ $index }}][handler]">
                                                <option value="hr" @selected(($row['handler'] ?? 'hr') === 'hr')>HR</option>
                                                <option value="it" @selected(($row['handler'] ?? 'hr') === 'it')>IT</option>
                                            </select>
                                        </td>
                                        <td>
                                            <label class="hrc-sr-only" for="category-hours-{{ $index }}">First reply, working hours</label>
                                            <input id="category-hours-{{ $index }}" type="number" min="1" max="200" name="categories[{{ $index }}][response_hours]" value="{{ $row['response_hours'] ?? '' }}" placeholder="8" style="width:90px">
                                        </td>
                                        <td>
                                            <label class="hrc-sr-only" for="category-days-{{ $index }}">Resolved, working days</label>
                                            <input id="category-days-{{ $index }}" type="number" min="1" max="60" name="categories[{{ $index }}][resolution_days]" value="{{ $row['resolution_days'] ?? '' }}" placeholder="5" style="width:90px">
                                        </td>
                                        <td>
                                            <label class="hrc-sr-only" for="category-confidential-{{ $index }}">Confidential</label>
                                            <input id="category-confidential-{{ $index }}" type="checkbox" name="categories[{{ $index }}][confidential]" value="1" @checked(! empty($row['confidential']))>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <button type="submit" class="primary">Save categories</button>
                </form>
            </details>
        </div>
        </section>
    @endif

    <section class="hr-panel" id="tab-exit" aria-label="Resignation & exit">
        <p class="muted">Resign here and follow what happens next. Only you, your manager and HR see your resignation.</p>
        @include('hr.exits._sections', $exit)
    </section>
    </div>
</x-layouts.app>
