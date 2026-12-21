{{-- On HR Centre: the signed-in person's comp-off credit, the form to ask for more, and the credits they decide. --}}
@php
    use App\Hr\LeaveDesk;
    use App\Hr\LeaveRules\CompOff;
    use App\Models\HrCompOffCredit;

    $compOff = app(CompOff::class);
    $compOffToday = LeaveDesk::today();
    $compOffUsable = $compOff->usable(auth()->user(), $compOffToday);
    $compOffMine = $compOff->mine(auth()->user());
    $compOffWaiting = $compOff->waitingFor(auth()->user());
    $compOffLeft = (float) $compOffUsable->sum(fn (HrCompOffCredit $credit): float => $credit->remaining());
@endphp
@if ($compOffWaiting->isNotEmpty())
    <div class="card" id="comp-off-decide">
        <h2>Comp-off credit waiting for your decision ({{ $compOffWaiting->count() }})</h2>
        @include('hr.leave-rules._comp-off-waiting', ['credits' => $compOffWaiting, 'from' => 'hr'])
    </div>
@endif

<div class="card" id="comp-off">
    <h2>My comp off</h2>
    <p>
        <strong class="hr-balance-left">{{ rtrim(rtrim(number_format($compOffLeft, 1), '0'), '.') }}</strong>
        <span class="muted">{{ $compOffLeft === 1.0 ? 'day' : 'days' }} of comp-off credit to use</span>
        @if ($compOffUsable->isNotEmpty())<br><span class="meta">The earliest expires on {{ $compOffUsable->min('expires_on')->format('j M Y') }}. Take it as comp-off leave in the form above; the oldest credit is used first.</span>@endif
    </p>
    <p class="muted">Comp off is a day off in return for working on a weekend or a public holiday. Ask for the credit, and once your manager or HR approves it, take the day off within {{ CompOff::EXPIRY_MONTHS }} months of the day worked.</p>

    <details class="hr-action" id="comp-off-ask" @if (old('worked_on')) open @endif>
    <summary>Ask for comp-off credit</summary>
    <form method="POST" action="{{ route('hr.comp-off.store') }}">
        @csrf
        <div class="fields">
            <div class="field">
                <label for="co-worked">Day worked</label>
                <input id="co-worked" name="worked_on" type="date" value="{{ old('worked_on') }}" required>
            </div>
            <div class="field">
                <label for="co-reason">What the work is for</label>
                <input id="co-reason" name="reason" maxlength="300" value="{{ old('worked_on') ? old('reason') : '' }}" required>
            </div>
        </div>
        <p><label><input type="checkbox" name="half_day" value="1" @checked(old('worked_on') && old('half_day'))> Half a day only</label></p>
        <button type="submit" class="primary">Ask for credit</button>
    </form>
    </details>

    @if ($compOffMine->isNotEmpty())
        <h3>My comp-off credit</h3>
        <div class="scroll">
            <table>
                <thead><tr><th>Day worked</th><th>Credit</th><th>Left</th><th>Use by</th><th>Status</th><th>Decided by</th></tr></thead>
                <tbody>
                    @foreach ($compOffMine as $credit)
                        @php $expired = $credit->expires_on->lessThan($compOffToday); @endphp
                        <tr>
                            <td>{{ $credit->worked_on->format('l j M Y') }}<br><span class="meta">{{ $credit->reason }}</span></td>
                            <td>{{ LeaveDesk::days($credit->days) }}</td>
                            <td>{{ $credit->status === HrCompOffCredit::APPROVED && ! $expired ? LeaveDesk::days($credit->remaining()) : '—' }}</td>
                            <td>{{ $credit->expires_on->format('j M Y') }}</td>
                            <td>
                                @if ($credit->status === HrCompOffCredit::APPROVED && $expired)
                                    <span class="pill pill-gray">Expired</span>
                                @else
                                    <span class="pill {{ ['pending' => 'pill-amber', 'approved' => 'pill-green', 'declined' => 'pill-red'][$credit->status] ?? 'pill-gray' }}">{{ HrCompOffCredit::STATUSES[$credit->status] ?? $credit->status }}</span>
                                @endif
                            </td>
                            <td>{{ $credit->decider?->name ?? '—' }}@if ($credit->decision_note)<br><span class="meta">{{ $credit->decision_note }}</span>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
