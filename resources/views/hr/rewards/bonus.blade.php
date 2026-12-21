@php
    use App\Models\HrBonusRun;

    $ownBonus = $lines->contains(fn ($line): bool => $line->user_id === $viewer->id && $line->eligible);
    $mayApprove = ! $run->isApproved() && $run->prepared_by !== $viewer->id && ! $ownBonus;
@endphp
<x-layouts.app title="Bonus {{ $run->year }}">
    @include('hr.rewards.partials.top', ['heading' => 'Bonus '.$run->year, 'intro' => 'Worked out on '.strtolower(HrBonusRun::BASES[$run->basis] ?? $run->basis).' for people who joined before '.$run->joined_before->format('j M Y').', paid on '.$run->pay_on->format('j M Y').'. Opening this page is recorded in the audit log.'])

    <div class="card">
        <p>
            <span class="pill {{ $run->isApproved() ? 'pill-green' : 'pill-amber' }}">{{ HrBonusRun::STATUSES[$run->status] ?? $run->status }}</span>
            Prepared by {{ $run->preparer?->name ?? '—' }}.@if ($run->isApproved()) Approved by {{ $run->approver?->name ?? '—' }} on {{ $run->approved_at?->format('j M Y') }}.@endif
            Multipliers:
            @foreach ($bands as $band => $row)
                rating {{ $row['label'] }} × {{ $run->multipliers[$band] ?? 0 }}@if (! $loop->last), @endif
            @endforeach; no rating × {{ $run->multipliers['none'] ?? 1 }}.
        </p>
        <p>Total: @forelse ($totals as $currency => $total)<strong>{{ $currency }} {{ number_format($total, 2) }}</strong>@if (! $loop->last), @endif @empty nothing. @endforelse</p>
        @if ($run->isApproved())
            <p><a href="{{ route('hr.rewards.bonus.download', $run) }}">Download the file for payroll</a> · <a href="{{ route('hr.rewards.letters.index') }}#prepare">Prepare the bonus letters</a></p>
        @else
            <form method="POST" action="{{ route('hr.rewards.bonus.recalculate', $run) }}" data-confirm="Work the bonus out again from today's pay, grades and ratings?">
                @csrf
                <button type="submit">Work it out again</button>
            </form>
            @if ($mayApprove)
                <form method="POST" action="{{ route('hr.rewards.bonus.approve', $run) }}" data-confirm="Approve the bonus of {{ $run->year }}? It no longer changes and can be sent to payroll.">
                    @csrf
                    <button type="submit" class="primary">Approve the bonus</button>
                </form>
            @else
                <p class="meta">{{ $ownBonus && $run->prepared_by !== $viewer->id ? 'Your own bonus is in this run' : 'You prepared or last worked out this bonus' }}, so someone else in HR, or an administrator, approves it.</p>
            @endif
        @endif
    </div>

    <div class="card">
        <h2>People ({{ $lines->count() }})</h2>
        <div class="scroll">
            <table>
                <thead><tr><th>Name</th><th>Grade</th><th>Qualifies</th><th>Base a month</th><th>Bonus months</th><th>Rating</th><th>Multiplier</th><th>Months served</th><th>Bonus</th><th>Note</th></tr></thead>
                <tbody>
                    @foreach ($lines as $line)
                        <tr>
                            <td>{{ $line->user?->name }}</td>
                            <td>{{ $line->grade?->code ?? '—' }}</td>
                            <td><span class="pill {{ $line->eligible ? 'pill-green' : 'pill-gray' }}">{{ $line->eligible ? 'Yes' : 'No' }}</span></td>
                            <td>{{ $line->currency }} {{ number_format((float) $line->base_amount, 2) }}</td>
                            <td>{{ $line->bonus_months }}</td>
                            <td>{{ $line->rating ?? '—' }}</td>
                            <td>{{ $line->multiplier }}</td>
                            <td>{{ $line->months_served }}</td>
                            <td><strong>{{ number_format((float) $line->amount, 2) }}</strong></td>
                            <td>{{ $line->note ?? '' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</x-layouts.app>
