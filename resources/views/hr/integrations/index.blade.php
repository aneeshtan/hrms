{{-- Integrations (App\Http\Controllers\Hr\IntegrationsController): API clients, webhook endpoints and their delivery
     log, and the door scanner's token. HR for the whole group and administrators only. A token or secret appears once,
     in the answer to the form that made it. --}}
@php
    use App\Hr\Integrations\ApiClients;
    use App\Models\HrWebhookDelivery;

    $when = fn ($time): string => $time === null ? '—' : $time->timezone(config('app.timezone'))->format('j M Y, H:i');
@endphp
<x-layouts.app title="Integrations">
    @include('hr.partials.nav')
    @push('styles')
        <link rel="stylesheet" href="{{ asset('assets/css/hr-integrations.css') }}?v={{ @filemtime(public_path('assets/css/hr-integrations.css')) }}">
    @endpush

    <div class="hr-head">
        <div>
            <h1>Integrations</h1>
            <p class="muted">Connect a payroll provider, an ERP or an identity system: give it an API token to read or send HR data, and tell it when something changes. <a href="{{ route('hr.integrations.reference') }}">Read the API reference</a>. To join other installs of this HR system as a head office and its subsidiaries, open <a href="{{ route('hr.links.index') }}">Linked installs</a>.</p>
        </div>
    </div>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if ($errors->any())
        <ul class="errors" role="alert">
            @foreach ($errors->all() as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    @endif

    @if ($revealed)
        <div class="card hr-secret" role="status">
            <h2>{{ $revealed['label'] }}</h2>
            <p><code class="hr-secret-value">{{ $revealed['value'] }}</code></p>
            <p class="muted">{{ $revealed['hint'] }}</p>
        </div>
    @endif

    <div class="card" id="clients">
        <h2>API clients ({{ $clients->count() }})</h2>
        <p class="muted">Each client reads or sends only what its permissions allow, and only for the people its data limit reaches. Pay is never sent with people; only a client with the payroll inputs permission reads the inputs of checked payroll runs.</p>
        @if ($clients->isEmpty())
            <p class="muted">No clients yet.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Name</th><th>Token starts</th><th>Permissions</th><th>Whose data</th><th>Last used</th><th>Ends</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($clients as $client)
                            <tr>
                                <td>{{ $client->name }}<br><span class="meta">by {{ $client->creator?->name ?? '—' }}, {{ $when($client->created_at) }}</span></td>
                                <td><code>{{ $client->token_prefix }}…</code></td>
                                <td>{{ implode(', ', $client->scopes ?? []) }}</td>
                                <td>{{ ApiClients::limitLabel($client->data_level, $client->data_country, $client->dataCompany) }}</td>
                                <td>{{ $when($client->last_used_at) }}@if ($client->last_used_ip)<br><span class="meta">{{ $client->last_used_ip }}</span>@endif</td>
                                <td>{{ $client->expires_at === null ? 'No end date' : $when($client->expires_at) }}</td>
                                <td>
                                    @if ($client->revoked_at)
                                        <span class="pill pill-gray">Revoked</span>
                                    @elseif (! $client->isActive())
                                        <span class="pill pill-amber">Expired</span>
                                    @else
                                        <span class="pill pill-green">Active</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($client->revoked_at === null)
                                        <div class="row">
                                            <form method="POST" action="{{ route('hr.integrations.clients.rotate', $client) }}" data-confirm="Give {{ $client->name }} a new token? The old one stops working at once.">
                                                @csrf
                                                <button type="submit">New token</button>
                                            </form>
                                            <form method="POST" action="{{ route('hr.integrations.clients.revoke', $client) }}" data-confirm="Revoke {{ $client->name }}? Its token stops working for good.">
                                                @csrf
                                                <button type="submit">Revoke</button>
                                            </form>
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <details class="hr-action" @if ($clients->isEmpty() || old('scopes')) open @endif>
            <summary>Add an API client</summary>
            <form method="POST" action="{{ route('hr.integrations.clients.store') }}">
                @csrf
                <div class="fields">
                    <div class="field">
                        <label for="client-name">Name</label>
                        <input id="client-name" name="name" maxlength="120" required value="{{ old('scopes') ? old('name') : '' }}" placeholder="Payroll provider">
                    </div>
                    <div class="field">
                        <label for="client-days">Token works for (days)</label>
                        <input id="client-days" name="days" type="number" min="1" max="{{ $maxDays }}" value="{{ old('days', 365) }}">
                        <span class="meta">Empty for no end date.</span>
                    </div>
                </div>
                <fieldset class="field">
                    <legend>Permissions</legend>
                    @foreach ($scopes as $scope => $label)
                        <label><input type="checkbox" name="scopes[]" value="{{ $scope }}" @checked(in_array($scope, (array) old('scopes', []), true))> <code>{{ $scope }}</code> {{ $label }}</label>
                    @endforeach
                </fieldset>
                @include('hr.integrations._limit', ['prefix' => 'client'])
                <button type="submit" class="primary">Add client and show its token</button>
            </form>
        </details>
    </div>

    <div class="card" id="webhooks">
        <h2>Webhooks ({{ $endpoints->count() }})</h2>
        <p class="muted">An address on the public internet (https) told when something happens. Each delivery carries ids and dates, never pay or private details, and is signed with the endpoint's secret. A delivery that fails is tried again {{ \App\Jobs\Hr\DeliverWebhook::MAX_ATTEMPTS - 1 }} more times over a few hours; then the endpoint is marked failing until a delivery succeeds.</p>
        @if ($endpoints->isNotEmpty())
            <div class="scroll">
                <table>
                    <thead><tr><th>Name</th><th>Address</th><th>Events</th><th>Whose data</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($endpoints as $endpoint)
                            <tr>
                                <td>{{ $endpoint->name }}</td>
                                <td><code>{{ \Illuminate\Support\Str::before($endpoint->url, '?') }}</code></td>
                                <td>{{ implode(', ', $endpoint->events ?? []) }}</td>
                                <td>{{ ApiClients::limitLabel($endpoint->data_level, $endpoint->data_country, $endpoint->dataCompany) }}</td>
                                <td>
                                    @if (! $endpoint->is_active)
                                        <span class="pill pill-gray">Off</span>
                                    @elseif ($endpoint->isFailing())
                                        <span class="pill pill-red">Failing since {{ $when($endpoint->failing_since) }}</span>
                                    @else
                                        <span class="pill pill-green">On</span>
                                    @endif
                                    @if ($endpoint->last_success_at)<br><span class="meta">Last delivered {{ $when($endpoint->last_success_at) }}</span>@endif
                                </td>
                                <td>
                                    <div class="row">
                                        <form method="POST" action="{{ route('hr.integrations.endpoints.test', $endpoint) }}">
                                            @csrf
                                            <button type="submit">Send test event</button>
                                        </form>
                                        <form method="POST" action="{{ route('hr.integrations.endpoints.toggle', $endpoint) }}">
                                            @csrf
                                            @method('PUT')
                                            <input type="hidden" name="active" value="{{ $endpoint->is_active ? 0 : 1 }}">
                                            <button type="submit">{{ $endpoint->is_active ? 'Switch off' : 'Switch on' }}</button>
                                        </form>
                                        <form method="POST" action="{{ route('hr.integrations.endpoints.rotate', $endpoint) }}" data-confirm="Give {{ $endpoint->name }} a new signing secret? Deliveries from now on are signed with it.">
                                            @csrf
                                            <button type="submit">New secret</button>
                                        </form>
                                        <form method="POST" action="{{ route('hr.integrations.endpoints.destroy', $endpoint) }}" data-confirm="Remove {{ $endpoint->name }} and its delivery log?">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit">Remove</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <details class="hr-action" @if (old('events')) open @endif>
            <summary>Add a webhook endpoint</summary>
            <form method="POST" action="{{ route('hr.integrations.endpoints.store') }}">
                @csrf
                <div class="fields">
                    <div class="field">
                        <label for="endpoint-name">Name</label>
                        <input id="endpoint-name" name="name" maxlength="120" required value="{{ old('events') ? old('name') : '' }}" placeholder="ERP">
                    </div>
                    <div class="field">
                        <label for="endpoint-url">Address</label>
                        <input id="endpoint-url" name="url" type="url" maxlength="500" required value="{{ old('url') }}" placeholder="https://erp.example.com/hr-events">
                        <span class="meta">https only, on the public internet.</span>
                    </div>
                </div>
                <fieldset class="field">
                    <legend>Events</legend>
                    @foreach ($events as $event => $label)
                        <label><input type="checkbox" name="events[]" value="{{ $event }}" @checked(in_array($event, (array) old('events', []), true))> <code>{{ $event }}</code> {{ $label }}</label>
                    @endforeach
                </fieldset>
                @include('hr.integrations._limit', ['prefix' => 'endpoint'])
                <button type="submit" class="primary">Add endpoint and show its secret</button>
            </form>
        </details>

        <h3>Delivery log</h3>
        @if ($deliveries->isEmpty())
            <p class="muted">Nothing sent yet.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>When</th><th>Endpoint</th><th>Event</th><th>Status</th><th>Tries</th><th>Answer</th><th>Last error</th></tr></thead>
                    <tbody>
                        @foreach ($deliveries as $delivery)
                            <tr>
                                <td>{{ $when($delivery->created_at) }}</td>
                                <td>{{ $delivery->endpoint?->name ?? '—' }}</td>
                                <td><code>{{ $delivery->event }}</code></td>
                                <td><span class="pill {{ HrWebhookDelivery::PILLS[$delivery->status] ?? 'pill-gray' }}">{{ HrWebhookDelivery::STATUSES[$delivery->status] ?? $delivery->status }}</span>@if ($delivery->status === HrWebhookDelivery::PENDING && $delivery->next_attempt_at)<br><span class="meta">Next try {{ $when($delivery->next_attempt_at) }}</span>@endif</td>
                                <td>{{ $delivery->attempts }}</td>
                                <td>{{ $delivery->response_code ?? '—' }}@if ($delivery->response_excerpt)<br><span class="meta">{{ $delivery->response_excerpt }}</span>@endif</td>
                                <td>{{ $delivery->last_error ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="card" id="scanner">
        <h2>Door scanner token</h2>
        <p class="muted">The token the scanner's export bot uses to post the Daily report to Attendance. It does nothing else.</p>
        @if ($scannerTokens->isNotEmpty())
            <div class="scroll">
                <table>
                    <thead><tr><th>Name</th><th>Token starts</th><th>Last used</th><th>Ends</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($scannerTokens as $token)
                            <tr>
                                <td>{{ $token->name }}</td>
                                <td><code>{{ $token->token_prefix }}…</code></td>
                                <td>{{ $when($token->last_used_at) }}</td>
                                <td>{{ $when($token->expires_at) }}</td>
                                <td>@if ($token->revoked_at)<span class="pill pill-gray">Revoked</span>@elseif ($token->isActive())<span class="pill pill-green">Active</span>@else<span class="pill pill-amber">Expired</span>@endif</td>
                                <td>
                                    @if ($token->isActive())
                                        <form method="POST" action="{{ route('hr.integrations.scanner-tokens.revoke', $token) }}" data-confirm="Revoke {{ $token->name }}? The scanner bot stops posting until it has a new token.">
                                            @csrf
                                            <button type="submit">Revoke</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <details class="hr-action" @if ($scannerTokens->isEmpty()) open @endif>
            <summary>Issue a door scanner token</summary>
            <form method="POST" action="{{ route('hr.integrations.scanner-tokens.store') }}">
                @csrf
                <div class="fields">
                    <div class="field">
                        <label for="scanner-name">Name</label>
                        <input id="scanner-name" name="name" maxlength="120" required value="Door scanner bot">
                    </div>
                    <div class="field">
                        <label for="scanner-days">Works for (days)</label>
                        <input id="scanner-days" name="days" type="number" min="1" max="{{ $scannerMaxDays }}" required value="365">
                    </div>
                </div>
                <button type="submit" class="primary">Issue and show the token</button>
            </form>
        </details>
    </div>
</x-layouts.app>
