{{-- Linked installs (App\Http\Controllers\Hr\LinkedInstallsController): other installs of this HR system joined as a
     head office and its subsidiaries. HR for the whole group and administrators only. An invitation appears once, in
     the answer to the form that made it; no secret is ever shown. --}}
@php
    use App\Models\HrLink;

    $when = fn ($time): string => $time === null ? 'Never' : $time->timezone(config('app.timezone'))->format('j M Y, H:i');
    $pills = [HrLink::CONNECTED => 'pill-green', HrLink::PAUSED => 'pill-amber', HrLink::ENDED => 'pill-gray'];
@endphp
<x-layouts.app title="Linked installs">
    @include('hr.partials.nav')
    <div class="hr-head">
        <div>
            <h1>Linked installs</h1>
            <p class="muted">Join this install with other installs of the same HR system, each on its own address and database: one head office, and subsidiaries that report to it. A subsidiary chooses what it shares and sends it in the background. People can also be transferred between linked installs. <a href="{{ route('hr.links.transfers.index') }}">Transfers</a>@if ($waitingTransfers > 0) ({{ $waitingTransfers }} waiting)@endif.</p>
        </div>
    </div>
    @include('hr.links._head')

    @if ($invitation)
        <div class="card hr-secret" role="status">
            <h2>Invitation for a subsidiary</h2>
            <p><code class="hr-secret-value">{{ $invitation }}</code></p>
            <p class="muted">Copy it now: it is shown only this once. Give it to the subsidiary's administrator, who pastes it on their Linked installs page. It works once, within {{ $invitationHours }} hours. It carries this install's address and a one-time code, never a password.</p>
        </div>
    @endif

    <div class="card" id="links">
        <h2>Links ({{ $links->count() }})</h2>
        @if ($links->isEmpty())
            <p class="muted">This install is not linked to any other yet.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Install</th><th>It is</th><th>Status</th><th>Last heard from</th><th>Last sync</th><th>Shared</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($links as $link)
                            <tr>
                                <td>{{ $link->remote_name }}<br><span class="meta">{{ $link->remote_url }}</span></td>
                                <td>{{ $link->remoteRole() }}</td>
                                <td>
                                    <span class="pill {{ $pills[$link->status] ?? 'pill-gray' }}">{{ $link->isEnded() ? 'No longer linked' : ucfirst($link->status) }}</span>
                                    @if ($link->status === HrLink::PAUSED)<br><span class="meta">by {{ $link->paused_by === HrLink::PAUSED_HERE ? 'this install' : 'the other install' }}</span>@endif
                                    @if ($link->last_error && ! $link->isEnded())<br><span class="meta">{{ $link->last_error }}</span>@endif
                                </td>
                                <td>{{ $when($link->last_contact_at) }}</td>
                                <td>{{ $when($link->last_sync_at) }}</td>
                                <td>{{ collect(HrLink::SWITCHES)->filter(fn ($label, $switch) => $link->{$switch} && ($switch !== 'share_pay' || $link->accept_pay))->implode(', ') ?: 'Nothing' }}</td>
                                <td><a href="{{ route('hr.links.show', $link) }}">Open</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="card" id="this-install">
        <h2>This install</h2>
        <form method="POST" action="{{ route('hr.links.rename') }}">
            @csrf
            @method('PUT')
            <div class="fields">
                <div class="field">
                    <label for="install-name">Name other installs see</label>
                    <input id="install-name" name="name" maxlength="120" required value="{{ old('name', $installName) }}">
                </div>
            </div>
            <button type="submit">Save name</button>
        </form>
    </div>

    @unless ($isSubsidiary)
        <div class="card" id="invite">
            <h2>This install is the head office: invite a subsidiary</h2>
            <p class="muted">Make a one-time invitation and give it to the subsidiary's administrator. Their install calls this one over https to connect; the two then agree a secret that signs everything between them and is never shown. Each invitation works once, within {{ $invitationHours }} hours.</p>
            <form method="POST" action="{{ route('hr.links.invite') }}">
                @csrf
                <button type="submit" class="primary">Make an invitation</button>
            </form>
        </div>
    @endunless

    <div class="card" id="connect">
        <h2>This install is a subsidiary: connect to the head office</h2>
        @if ($isSubsidiary)
            <p class="muted">This install already reports to a head office. An install reports to one head office at most; end that link first to connect to another.</p>
        @else
            <p class="muted">Paste the invitation the head office gave you. This install then calls the head office to connect. Nothing is shared until you switch it on for the link.</p>
            <form method="POST" action="{{ route('hr.links.connect') }}">
                @csrf
                <div class="fields">
                    <div class="field">
                        <label for="invitation">Invitation</label>
                        <textarea id="invitation" name="invitation" rows="3" maxlength="2000" required autocomplete="off" spellcheck="false"></textarea>
                    </div>
                </div>
                <button type="submit" class="primary">Connect</button>
            </form>
        @endif
    </div>
</x-layouts.app>
