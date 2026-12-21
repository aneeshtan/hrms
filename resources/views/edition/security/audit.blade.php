{{-- The audit log of the HR edition (App\Edition\AuditTrail): filtered by date, who and action, newest first, fifty to
     a page, with a CSV export of the same filter. Values an entry changed are shown only to those who see everyone's
     pay, and are redacted again before they are shown. --}}
@php
    use App\Edition\AuditTrail;

    $when = fn ($time): string => $time === null ? '—' : $time->timezone(config('app.timezone'))->format('j M Y, H:i:s');
    $json = fn (?array $value): string => $value === null ? '' : (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
@endphp
<x-layouts.app title="Audit log">
    @include('hr.partials.nav', ['hrLinks' => false])

    <div class="hr-head">
        <div>
            <h1>Audit log</h1>
            <p class="muted">Every change to HR records, settings, accounts and access: who, what, when and from which address. Entries cannot be changed or deleted. <a href="{{ route('hr.security.index') }}">Back to Security and data</a>.</p>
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
        <form method="GET" action="{{ route('hr.security.audit') }}" class="fields" role="search">
            <div class="field">
                <label for="audit-from">From</label>
                <input id="audit-from" name="from" type="date" value="{{ $filters['from'] }}">
            </div>
            <div class="field">
                <label for="audit-to">To</label>
                <input id="audit-to" name="to" type="date" value="{{ $filters['to'] }}">
            </div>
            <div class="field">
                <label for="audit-who">Who (name or email)</label>
                <input id="audit-who" name="who" type="search" maxlength="120" value="{{ $filters['who'] }}">
            </div>
            <div class="field">
                <label for="audit-action">What</label>
                <select id="audit-action" name="action">
                    <option value="">Every action</option>
                    @foreach ($actions as $action)
                        <option value="{{ $action }}" @selected($filters['action'] === $action)>{{ AuditTrail::actionLabel($action) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field"><button type="submit">Show</button></div>
        </form>
        <p><a href="{{ route('hr.security.audit.export', array_filter($filters)) }}">Download these entries as CSV</a> <span class="meta">(at most {{ number_format(AuditTrail::EXPORT_LIMIT) }}, newest first; the download is itself recorded)</span></p>
        @unless ($showsValues)
            <p class="muted">The values each entry changed are shown only to people who see everyone's pay, as a change can carry pay figures.</p>
        @endunless

        @if ($entries->isEmpty())
            <p class="muted">No entries match.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>When</th><th>Who</th><th>What</th><th>Record</th><th>Address</th>@if ($showsValues)<th>Values</th>@endif</tr></thead>
                    <tbody>
                        @foreach ($entries as $entry)
                            <tr>
                                <td>{{ $when($entry->created_at) }}</td>
                                <td>{{ $entry->user?->name ?? 'System' }}@if ($entry->user)<br><span class="meta">{{ $entry->user->email }}</span>@endif</td>
                                <td>{{ AuditTrail::actionLabel($entry->action) }}</td>
                                <td>{{ $entry->entity_type ? $entry->entity_type.' '.$entry->entity_id : '—' }}</td>
                                <td>{{ $entry->ip_address ?? '—' }}</td>
                                @if ($showsValues)
                                    @php $values = $trail->values($entry); @endphp
                                    <td>
                                        @if (array_filter($values) === [])
                                            —
                                        @else
                                            <details>
                                                <summary>Show</summary>
                                                @foreach (['before' => 'Before', 'after' => 'After', 'context' => 'Context'] as $part => $label)
                                                    @if ($values[$part] !== null)
                                                        <p class="meta">{{ $label }}</p>
                                                        <pre>{{ $json($values[$part]) }}</pre>
                                                    @endif
                                                @endforeach
                                            </details>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $entries->links() }}
        @endif
    </div>
</x-layouts.app>
