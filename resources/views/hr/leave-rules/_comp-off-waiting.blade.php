{{-- The comp-off credits waiting for the signed-in person's decision. $from is "rules" on the Leave rules page. --}}
@php use App\Hr\LeaveDesk; @endphp
@if ($credits->isEmpty())
    <p class="muted">No comp-off credit is waiting for your decision.</p>
@else
    <div class="scroll">
        <table>
            <thead><tr><th>Person</th><th>Day worked</th><th>Credit</th><th>Reason</th><th>Use by</th><th>Decision</th></tr></thead>
            <tbody>
                @foreach ($credits as $credit)
                    <tr>
                        <td>{{ $credit->user->name }}</td>
                        <td>{{ $credit->worked_on->format('l j M Y') }}</td>
                        <td>{{ LeaveDesk::days($credit->days) }}</td>
                        <td>{{ $credit->reason }}</td>
                        <td>{{ $credit->expires_on->format('j M Y') }}</td>
                        <td>
                            <form method="POST" action="{{ route('hr.comp-off.decide', $credit) }}" class="row">
                                @csrf @method('PUT')
                                @if (($from ?? null) === 'rules')<input type="hidden" name="from" value="rules">@endif
                                <label class="hrc-sr-only" for="co-note-{{ $credit->id }}">Note for {{ $credit->user->name }}</label>
                                <input id="co-note-{{ $credit->id }}" name="note" maxlength="300" placeholder="Note (needed to decline)">
                                <button type="submit" name="decision" value="approve" class="primary">Approve</button>
                                <button type="submit" name="decision" value="decline">Decline</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
