{{-- One person's own claims of one kind, newest first. --}}
@if ($claims->isNotEmpty())
    <div class="scroll" style="margin-top:10px">
        <table>
            <thead><tr><th>Claim</th><th>Amount</th><th>Status</th><th>Payment</th><th></th></tr></thead>
            <tbody>
                @foreach ($claims as $claim)
                    <tr>
                        <td>{{ $claim->title }}@if ($claim->is_late) <span class="pill pill-amber">Late</span>@endif</td>
                        <td>{{ $claimAmount($claim) }}</td>
                        <td><span class="pill {{ $claim->statusPill() }}">{{ $claim->statusLabel() }}</span></td>
                        <td>{{ $claim->paymentLabel() ?? '—' }}</td>
                        <td><a href="{{ route('hr.travel.claims.show', $claim) }}">Open</a></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
