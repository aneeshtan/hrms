{{-- Transfers between linked installs (App\Http\Controllers\Hr\LinkTransfersController::index): the transfers of the
     people this HR person looks after, the form to start one, and for HR for the whole group those coming in. --}}
@php
    use App\Models\HrLinkTransfer;

    $day = fn ($date): string => $date === null ? '—' : $date->format('j M Y');
    $pill = fn (string $status): string => match ($status) {
        HrLinkTransfer::COMPLETED, HrLinkTransfer::ACCEPTED => 'pill-green',
        HrLinkTransfer::DECLINED, HrLinkTransfer::CANCELLED => 'pill-gray',
        default => 'pill-amber',
    };
@endphp
<x-layouts.app title="Transfers between installs">
    @include('hr.partials.nav')
    <div class="hr-head">
        <div>
            <h1>Transfers between installs</h1>
            <p class="muted">Move a person to a linked install of the group. HR who looks after the person starts it, a second person in HR approves it, and only then is anything sent. The receiving install accepts or declines it; once accepted, the person's leaving is recorded here on the effective date.@if ($whole) <a href="{{ route('hr.links.index') }}">Linked installs</a>.@endif</p>
        </div>
    </div>
    @include('hr.links._head')

    @if ($whole)
        <div class="card" id="incoming">
            <h2>Coming in ({{ $incoming->where('status', HrLinkTransfer::WAITING)->count() }} waiting)</h2>
            @if ($incoming->isEmpty())
                <p class="muted">No transfers to this install.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Person</th><th>From</th><th>Effective</th><th>Status</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($incoming as $transfer)
                                <tr>
                                    <td>{{ $transfer->person_name }}</td>
                                    <td>{{ $transfer->origin_name }}</td>
                                    <td>{{ $day($transfer->effective_on) }}</td>
                                    <td><span class="pill {{ $pill($transfer->status) }}">{{ $transfer->statusLabel() }}</span></td>
                                    <td><a href="{{ route('hr.links.transfers.show', $transfer) }}">Open</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endif

    <div class="card" id="outgoing">
        <h2>Going out</h2>
        @if ($outgoing->isEmpty())
            <p class="muted">No transfers of the people you look after.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Person</th><th>To</th><th>Effective</th><th>Started by</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($outgoing as $transfer)
                            <tr>
                                <td>{{ $transfer->person_name }}</td>
                                <td>{{ $transfer->destination_name }}</td>
                                <td>{{ $day($transfer->effective_on) }}</td>
                                <td>{{ $transfer->creator?->name ?? '—' }}</td>
                                <td>
                                    <span class="pill {{ $pill($transfer->status) }}">{{ $transfer->statusLabel() }}</span>
                                    @if ($transfer->decline_reason)<br><span class="meta">{{ $transfer->decline_reason }}</span>@endif
                                </td>
                                <td>
                                    @if ($transfer->status === HrLinkTransfer::PREPARING)
                                        <div class="row">
                                            @if ($transfer->created_by !== $actor->id && $transfer->user_id !== $actor->id)
                                                <form method="POST" action="{{ route('hr.links.transfers.approve', $transfer) }}" data-confirm="Approve and send the transfer of {{ $transfer->person_name }} to {{ $transfer->destination_name }}?">
                                                    @csrf
                                                    <button type="submit" class="primary">Approve and send</button>
                                                </form>
                                            @endif
                                            <form method="POST" action="{{ route('hr.links.transfers.cancel', $transfer) }}">
                                                @csrf
                                                <button type="submit">Cancel</button>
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
    </div>

    <div class="card" id="start">
        <h2>Start a transfer</h2>
        @if ($destinations === [])
            <p class="muted">There is no connected install to transfer anyone to.</p>
        @else
            <p class="muted">What is sent: name, work email, job title, grade, employment type, employee number, the date they joined the group, date of birth, nationality, gender, personal phone and emergency contact, a summary of their job changes, their leave balances and a list of their documents (never the files or their numbers). Pay goes only where both installs agreed to share it.</p>
            <form method="POST" action="{{ route('hr.links.transfers.store') }}">
                @csrf
                <div class="fields">
                    <div class="field">
                        <label for="transfer-person">Person</label>
                        <select id="transfer-person" name="person_id" required>
                            <option value="">Choose…</option>
                            @foreach ($people as $person)
                                <option value="{{ $person->id }}" @selected((int) old('person_id') === $person->id)>{{ $person->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="transfer-destination">To</label>
                        <select id="transfer-destination" name="destination" required>
                            @foreach ($destinations as $destination)
                                <option value="{{ $destination['value'] }}" @selected(old('destination') === $destination['value'])>{{ $destination['label'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="transfer-date">Effective date</label>
                        <input id="transfer-date" type="date" name="effective_on" required value="{{ old('effective_on') }}">
                    </div>
                </div>
                <button type="submit">Start the transfer</button>
            </form>
        @endif
    </div>

    @if ($whole && $relayed->isNotEmpty())
        <div class="card" id="relayed">
            <h2>Passed between subsidiaries</h2>
            <div class="scroll">
                <table>
                    <thead><tr><th>Person</th><th>From</th><th>To</th><th>Effective</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($relayed as $transfer)
                            <tr><td>{{ $transfer->person_name }}</td><td>{{ $transfer->origin_name }}</td><td>{{ $transfer->destination_name }}</td><td>{{ $day($transfer->effective_on) }}</td><td>{{ $transfer->statusLabel() }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</x-layouts.app>
