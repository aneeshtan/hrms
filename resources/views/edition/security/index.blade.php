{{-- Security and data (App\Http\Controllers\Edition\SecurityController): the controls of this install read from its
     running configuration, the latest audit entries, the controls summary and a person's data export. Administrators
     and HR for the whole group only. No value here is typed in, and nothing here claims a certification. --}}
@php
    use App\Edition\AuditTrail;

    $when = fn ($time): string => $time === null ? '—' : $time->timezone(config('app.timezone'))->format('j M Y, H:i');
    $plural = fn (int $count, string $one, string $many): string => $count.' '.($count === 1 ? $one : $many);
@endphp
<x-layouts.app title="Security and data">
    @include('hr.partials.nav', ['hrLinks' => false])

    <div class="hr-head">
        <div>
            <h1>Security and data</h1>
            <p class="muted">How this install protects people's data, read from its running settings as of {{ $when($generatedAt) }}. It describes the controls in place; it is not a certification.</p>
        </div>
        <div class="row">
            <a class="hr-button hr-button-primary" href="{{ route('hr.security.summary') }}">Controls summary</a>
            <a class="hr-button" href="{{ route('hr.security.summary.download') }}">Download it</a>
            <a class="hr-button" href="{{ route('hr.security.audit') }}">Audit log</a>
        </div>
    </div>

    @if ($errors->any())
        <ul class="errors" role="alert">
            @foreach ($errors->all() as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    @endif

    <div class="card">
        <h2>Signing in</h2>
        @include('edition.security._controls', ['controls' => $signIn])
    </div>

    <div class="card">
        <h2>Encrypted at rest</h2>
        @include('edition.security._controls', ['controls' => $encryption['controls']])
        <details>
            <summary>The {{ count($encryption['columns']) }} tables with encrypted columns</summary>
            <div class="scroll">
                <table>
                    <thead><tr><th>Table</th><th>Encrypted columns</th></tr></thead>
                    <tbody>
                        @foreach ($encryption['columns'] as $table => $columns)
                            <tr><td><code>{{ $table }}</code></td><td>{{ implode(', ', $columns) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    </div>

    <div class="card">
        <h2>Where the data lives</h2>
        @include('edition.security._controls', ['controls' => $hosting])
    </div>

    <div class="card">
        <h2>Who has the widest access</h2>
        <div class="scroll">
            <table>
                <tbody>
                    <tr><th scope="row">Administrators</th><td>{{ $accessCounts['administrators'] }}</td><td>Everything, including branding, staff accounts and who has HR access. <a href="{{ route('hr.accounts.index') }}">Staff accounts</a></td></tr>
                    <tr><th scope="row">HR for the whole group</th><td>{{ $accessCounts['group_hr'] }}</td><td>Every person's HR records and the group's settings. <a href="{{ route('hr.accounts.index') }}#roles">Roles and HR access</a></td></tr>
                    <tr><th scope="row">HR for part of the group</th><td>{{ $accessCounts['other_hr'] }}</td><td>Only the countries or companies their access names.</td></tr>
                    <tr><th scope="row">Managers who read only</th><td>{{ $accessCounts['viewers'] }}</td><td>Read the people of a country or company; change nothing.</td></tr>
                </tbody>
            </table>
        </div>
        @if ($accessCounts['pending_setup'] > 0)
            <p class="muted">{{ $plural($accessCounts['pending_setup'], 'of these people has', 'of these people have') }} not yet set a password and authenticator through their setup link.</p>
        @endif
    </div>

    <div class="card">
        <h2>Audit log</h2>
        @include('edition.security._controls', ['controls' => $auditing])
        @if ($recent->isEmpty())
            <p class="muted">Nothing recorded yet.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>When</th><th>Who</th><th>What</th><th>Record</th></tr></thead>
                    <tbody>
                        @foreach ($recent as $entry)
                            <tr>
                                <td>{{ $when($entry->created_at) }}</td>
                                <td>{{ $entry->user?->name ?? 'System' }}</td>
                                <td>{{ AuditTrail::actionLabel($entry->action) }}</td>
                                <td>{{ $entry->entity_type ? $entry->entity_type.' '.$entry->entity_id : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <p><a href="{{ route('hr.security.audit') }}">Search the whole audit log</a></p>
    </div>

    <div class="card" id="person-data">
        <h2>Export a person's data</h2>
        <p class="muted">When someone asks for the data HR keeps about them: their account and employee file, dependants, leave, attendance, the list of their documents (not the files) and their HR requests, as one JSON file. Each export is written to the audit log. Deleting a person's data is not offered here: what may be deleted, and when, depends on each country's rules on keeping records.</p>
        <form method="POST" action="{{ route('hr.security.person-data') }}" class="fields">
            @csrf
            <div class="field">
                <label for="person-data-email">Their work email</label>
                <input id="person-data-email" name="email" type="email" required maxlength="255" value="{{ old('email') }}" autocomplete="off">
            </div>
            <div class="field"><button type="submit">Download their data</button></div>
        </form>
    </div>
</x-layouts.app>
