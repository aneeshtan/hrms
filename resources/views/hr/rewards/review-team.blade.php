@php
    $pct = fn ($value): string => rtrim(rtrim(number_format((float) $value, 2), '0'), '.').'%';
    $limit = rtrim(rtrim(number_format((float) $review->manager_points, 2), '0'), '.');
@endphp
<x-layouts.app title="{{ $review->name }}: my team">
    @include('hr.partials.nav')
    <h1>{{ $review->name }}: my team</h1>
    <p class="muted">The proposed increases for the people who report to you, with new pay from {{ $review->effective_on->format('j M Y') }}. You may add or take off up to {{ $limit }} points for each person, with a reason. HR then calibrates and finalises. Keep these figures to yourself.</p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    <div class="card">
        @if (! $review->isOpen())
            <p><span class="pill pill-green">Finalised</span> The review is finalised, so proposals no longer change.</p>
        @endif
        @if ($lines->isEmpty())
            <p class="muted">Nobody who reports to you is in this review.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Name</th><th>Gross now</th><th>Rating</th><th>Proposal before you</th><th>Your adjustment</th><th>Total</th><th>New gross</th>@if ($review->isOpen())<th></th>@endif</tr></thead>
                    <tbody>
                        @foreach ($lines as $line)
                            <tr id="line-{{ $line->id }}">
                                <td>{{ $line->user?->name }}@if ($line->promoted) <span class="pill pill-blue">Promoted</span>@endif</td>
                                <td>{{ $line->currency }} {{ number_format($line->gross(), 2) }}</td>
                                <td>{{ $line->rating ?? '—' }}</td>
                                <td>{{ $pct($line->totalPct() - (float) $line->manager_adjust_pct) }}</td>
                                <td>{{ $pct($line->manager_adjust_pct) }}@if ($line->manager_reason) <span class="meta">{{ $line->manager_reason }}</span>@endif</td>
                                <td><strong>{{ $pct($line->totalPct()) }}</strong></td>
                                <td>{{ number_format($line->gross('new'), 2) }}</td>
                                @if ($review->isOpen())
                                    <td>
                                        <details class="hr-action">
                                            <summary>Adjust</summary>
                                            <form method="POST" action="{{ route('hr.rewards.review-lines.adjust', $line) }}">
                                                @csrf @method('PUT')
                                                <div class="fields">
                                                    <div class="field"><label for="points-{{ $line->id }}">Points to add (negative to take off)</label><input id="points-{{ $line->id }}" name="points" type="number" step="0.01" min="-{{ $limit }}" max="{{ $limit }}" value="{{ $line->manager_adjust_pct }}" required></div>
                                                    <div class="field"><label for="why-{{ $line->id }}">Why</label><input id="why-{{ $line->id }}" name="reason" maxlength="300" value="{{ $line->manager_reason }}"></div>
                                                </div>
                                                <button type="submit" class="primary">Save</button>
                                            </form>
                                        </details>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</x-layouts.app>
