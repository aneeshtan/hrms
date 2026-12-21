{{-- One linked install (App\Http\Controllers\Hr\LinkedInstallsController::show): its state, what is shared with what
     leaves this install and what never does, pay with its two-person rule, the sync log and the actions on the link. --}}
@php
    use App\Models\HrLink;

    $when = fn ($time): string => $time === null ? 'Never' : $time->timezone(config('app.timezone'))->format('j M Y, H:i');
    $ours = $link->isSubsidiary();
    $payOn = (bool) $link->{$payColumn};
@endphp
<x-layouts.app title="{{ $link->remote_name }}">
    @include('hr.partials.nav')
    <div class="hr-head">
        <div>
            <h1>{{ $link->remote_name }}</h1>
            <p class="muted">{{ $link->remoteRole() }} of this install, at {{ $link->remote_url }}. <a href="{{ route('hr.links.index') }}">All linked installs</a>.</p>
        </div>
    </div>
    @include('hr.links._head')

    <div class="card" id="state">
        <h2>Status</h2>
        <dl class="hr-facts">
            <div><dt>Status</dt><dd>
                @if ($link->isEnded())
                    No longer linked since {{ $when($link->ended_at) }}.
                    @if ($link->isHeadOffice()){{ $link->data_kept ? ' What was received is kept, frozen, for reference.' : ' What was received has been erased.' }}@endif
                @elseif ($link->status === HrLink::PAUSED)
                    Paused by {{ $link->paused_by === HrLink::PAUSED_HERE ? 'this install' : 'the other install' }}. Nothing is sent or taken.
                @else
                    Connected.
                @endif
            </dd></div>
            <div><dt>Last heard from</dt><dd>{{ $when($link->last_contact_at) }}</dd></div>
            <div><dt>Last sync</dt><dd>{{ $when($link->last_sync_at) }}</dd></div>
            <div><dt>Last full sync</dt><dd>{{ $when($link->last_full_sync_at) }}</dd></div>
            @if ($link->last_error && ! $link->isEnded())
                <div><dt>Last problem</dt><dd>{{ $link->last_error }}</dd></div>
            @endif
        </dl>
        @unless ($link->isEnded())
            <div class="row">
                @if ($ours && $link->isConnected())
                    <form method="POST" action="{{ route('hr.links.sync', $link) }}">
                        @csrf
                        <button type="submit" class="primary">Sync now</button>
                    </form>
                @endif
                @if ($link->isConnected())
                    <form method="POST" action="{{ route('hr.links.pause', $link) }}" data-confirm="Pause the link with {{ $link->remote_name }}? Nothing is sent or taken until this install resumes it.">
                        @csrf
                        <button type="submit">Pause</button>
                    </form>
                @elseif ($link->paused_by === HrLink::PAUSED_HERE)
                    <form method="POST" action="{{ route('hr.links.resume', $link) }}">
                        @csrf
                        <button type="submit">Resume</button>
                    </form>
                @endif
                @if ($link->isHeadOffice() && $link->isConnected())
                    <form method="POST" action="{{ route('hr.links.rotate', $link) }}" data-confirm="Replace the secret of this link? Both installs move to the new one at once.">
                        @csrf
                        <button type="submit">Replace the secret</button>
                    </form>
                @endif
            </div>
        @endunless
    </div>

    <div class="card" id="sharing">
        <h2>What {{ $ours ? 'this install shares' : $link->remote_name.' shares' }}</h2>
        <p class="muted">{{ $ours ? 'This install owns its data, so it chooses what goes to its head office. Turning a switch off also removes that data at the head office with the next sync.' : 'The subsidiary owns its data and chooses what it shares. Shown here as it last reported.' }}</p>
        @if ($ours && ! $link->isEnded())
            <form method="POST" action="{{ route('hr.links.sharing', $link) }}">
                @csrf
                @method('PUT')
        @endif
        <div class="scroll">
            <table>
                <thead><tr><th>Switch</th><th>On</th><th>What leaves {{ $ours ? 'this install' : 'the subsidiary' }}</th><th>What never does</th></tr></thead>
                <tbody>
                    @foreach ($switches as $switch => $label)
                        <tr>
                            <th scope="row">{{ $label }}</th>
                            <td>
                                @if ($switch === 'share_pay')
                                    {{ $link->share_pay ? 'Yes' : 'No' }}
                                @elseif ($ours && ! $link->isEnded())
                                    <label><input type="checkbox" name="{{ $switch }}" value="1" @checked($link->{$switch})> On</label>
                                @else
                                    {{ $link->{$switch} ? 'Yes' : 'No' }}
                                @endif
                            </td>
                            <td>{{ $explained[$switch]['sends'] }}</td>
                            <td>{{ $explained[$switch]['never'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($ours && ! $link->isEnded())
                <button type="submit">Save sharing</button>
            </form>
        @endif
    </div>

    <div class="card" id="pay">
        <h2>Pay</h2>
        <p>Pay crosses this link only when the subsidiary shares it and the head office accepts it. Now: the subsidiary {{ $link->share_pay ? 'shares it' : 'does not share it' }}, the head office {{ $link->accept_pay ? 'accepts it' : 'does not accept it' }}, so pay {{ $link->payAgreed() ? 'is sent' : 'is not sent' }}.</p>
        <p class="muted">Here this install {{ $ours ? 'shares' : 'accepts' }} pay: {{ $payOn ? 'on' : 'off' }}. Switching it on takes someone who sees pay for everyone at this install and a second such person to approve; the same person cannot do both. Switching it off takes one person.{{ $ours ? '' : ' Pay received is seen here only by people who see pay for the whole group.' }}</p>
        @unless ($link->isEnded())
            <div class="row">
                @if ($payOn || $payRequester)
                    <form method="POST" action="{{ route('hr.links.pay.off', $link) }}" data-confirm="Switch pay off for this link?">
                        @csrf
                        <button type="submit">{{ $payOn ? 'Switch pay off' : 'Withdraw the request' }}</button>
                    </form>
                @endif
                @if (! $payOn && $seesAllPay)
                    @if ($payRequester === null)
                        <form method="POST" action="{{ route('hr.links.pay.request', $link) }}">
                            @csrf
                            <button type="submit">Ask to switch pay on</button>
                        </form>
                    @elseif ($payRequester->id !== $actor->id)
                        <form method="POST" action="{{ route('hr.links.pay.approve', $link) }}" data-confirm="Approve switching pay on for {{ $link->remote_name }}?">
                            @csrf
                            <button type="submit" class="primary">Approve pay, asked by {{ $payRequester->name }}</button>
                        </form>
                    @else
                        <p class="muted">You asked to switch pay on. Someone else who sees pay for everyone approves it.</p>
                    @endif
                @endif
            </div>
        @endunless
    </div>

    <div class="card" id="log">
        <h2>Sync log</h2>
        @if ($outbox->isNotEmpty())
            <p class="muted">Messages waiting to reach {{ $link->remote_name }}:</p>
            <ul>
                @foreach ($outbox as $message)
                    <li>{{ ucfirst($message->kind) }}, {{ $message->status }}, {{ $message->attempts }} {{ $message->attempts === 1 ? 'try' : 'tries' }}@if ($message->last_error): {{ $message->last_error }}@endif</li>
                @endforeach
            </ul>
        @endif
        @if ($logs->isEmpty())
            <p class="muted">Nothing has been {{ $ours ? 'sent' : 'received' }} yet.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>When</th><th>What</th><th>Kind</th><th>Records</th><th>Result</th></tr></thead>
                    <tbody>
                        @foreach ($logs as $log)
                            <tr>
                                <td>{{ $when($log->created_at) }}</td>
                                <td>{{ ucfirst(str_replace('_', ' ', $log->dataset)) }}, {{ $log->direction }}</td>
                                <td>{{ $log->mode === 'full' ? 'Full' : 'Changes' }}</td>
                                <td>{{ number_format($log->records) }}</td>
                                <td>
                                    <span class="pill {{ $log->result === 'ok' ? 'pill-green' : 'pill-red' }}">{{ $log->result === 'ok' ? 'Done' : 'Failed' }}</span>
                                    @if ($log->error)<br><span class="meta">{{ $log->error }}</span>@endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="card" id="end">
        <h2>{{ $link->isEnded() ? 'After the link' : 'End the link' }}</h2>
        @if (! $link->isEnded())
            <p class="muted">Ending stops everything on this link at once, on both sides. It cannot be undone; to link again, make a new invitation.</p>
            <form method="POST" action="{{ route('hr.links.end', $link) }}" data-confirm="End the link with {{ $link->remote_name }}? This cannot be undone.">
                @csrf
                @if ($link->isHeadOffice())
                    <fieldset class="field">
                        <legend>What was received from {{ $link->remote_name }}</legend>
                        <label><input type="radio" name="keep" value="keep" required> Keep it, frozen and marked as no longer linked</label>
                        <label><input type="radio" name="keep" value="erase" required> Erase all of it</label>
                    </fieldset>
                @endif
                <button type="submit">End the link</button>
            </form>
        @elseif ($link->isHeadOffice() && $link->data_kept)
            <form method="POST" action="{{ route('hr.links.erase', $link) }}" data-confirm="Erase everything received from {{ $link->remote_name }}? This cannot be undone.">
                @csrf
                <button type="submit">Erase what was received</button>
            </form>
        @endif
        @if ($ours)
            <p class="muted">You can ask the head office to erase everything this install sent it. It does so, and records it, as soon as the message arrives.</p>
            <form method="POST" action="{{ route('hr.links.erase-request', $link) }}" data-confirm="Ask {{ $link->remote_name }} to erase everything this install sent?">
                @csrf
                <button type="submit">Ask the head office to erase our data</button>
            </form>
        @endif
    </div>
</x-layouts.app>
