{{-- HR Centre: what the person decides in someone else's place, and whom they name to decide for them while away. --}}
@php use App\Hr\Attendance\DayStatus; @endphp
@if ($standingIn->isNotEmpty() || $standingInItems !== null)
    <div class="card" id="standing-in">
        <h2>Deciding for others</h2>
        @if ($standingIn->isNotEmpty())
            <ul>
                @foreach ($standingIn as $delegation)
                    <li>For {{ $delegation->delegator?->name }}, {{ $delegation->starts_on->format('j M Y') }} to {{ $delegation->ends_on->format('j M Y') }}@if ($delegation->isActiveOn($today)) <span class="pill pill-blue">Now</span>@endif</li>
                @endforeach
            </ul>
            <p class="meta">While it runs, what waits for them as a manager waits for you too. Their team's leave requests are listed above with the others you decide; each decision you take shows it was taken on their behalf.</p>
        @endif
        @if ($standingInItems !== null)
            @if ($standingInItems['trips'] > 0 || $standingInItems['claims'] > 0)
                <p><a href="{{ route('hr.travel.index') }}#to-approve">{{ $standingInItems['trips'] }} trip{{ $standingInItems['trips'] === 1 ? '' : 's' }} and {{ $standingInItems['claims'] }} expense claim{{ $standingInItems['claims'] === 1 ? '' : 's' }} wait on Travel &amp; expenses</a></p>
            @endif
            @if ($standingInItems['explanations']->isNotEmpty())
                <h3>Attendance explanations ({{ $standingInItems['explanations']->count() }})</h3>
                <div class="scroll">
                    <table>
                        <thead><tr><th>Person</th><th>Day</th><th>Scanner showed</th><th>Reason</th><th>Decision</th></tr></thead>
                        <tbody>
                            @foreach ($standingInItems['explanations'] as $explanation)
                                <tr>
                                    <td>{{ $explanation->user?->name }}@foreach ($standingInItems['notes'][$explanation->id] ?? [] as $line)<br><span class="meta">{{ $line }}</span>@endforeach</td>
                                    <td>{{ $explanation->work_date->format('D j M Y') }}</td>
                                    <td>{{ DayStatus::STATUSES[$explanation->original_status]['label'] ?? $explanation->original_status }}</td>
                                    <td>{{ $explanation->reason }}</td>
                                    <td>
                                        <form method="POST" action="{{ route('hr.attendance.explanations.decide', $explanation) }}" class="row">
                                            @csrf @method('PUT')
                                            <input type="text" name="note" maxlength="200" placeholder="Note (optional)" aria-label="Note">
                                            <button type="submit" name="decision" value="accept" class="primary">Accept</button>
                                            <button type="submit" name="decision" value="reject">Reject</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endif
    </div>
@endif

@if ($approvesThings || $myDelegations->isNotEmpty())
    <div class="card" id="delegation">
        <h2>While you are away</h2>
        <p class="muted">Name a colleague to decide for you between two dates: your team's leave, trips, expense claims and attendance explanations wait for them too. They never decide their own request, and HR work, pay and second approvals of money are not passed on.</p>
        @foreach ($myDelegations as $delegation)
            <form method="POST" action="{{ route('hr.delegations.end', $delegation) }}" class="row" data-confirm="End this delegation now?">
                @csrf @method('DELETE')
                <span>{{ $delegation->delegate?->name }} decides for you from {{ $delegation->starts_on->format('j M Y') }} to {{ $delegation->ends_on->format('j M Y') }}@if ($delegation->isActiveOn($today)) <span class="pill pill-blue">Now</span>@endif</span>
                <button type="submit">End</button>
            </form>
        @endforeach
        <form method="POST" action="{{ route('hr.delegations.store') }}" class="fields">
            @csrf
            <input type="hidden" name="from" value="centre">
            <div class="field">
                @include('hr.partials.person-picker', ['name' => 'delegate_id', 'id' => 'my-delegate', 'label' => 'Who decides for you', 'scope' => 'all', 'required' => true, 'exclude' => auth()->id()])
            </div>
            <div class="field">
                <label for="my-deleg-from">From</label>
                <input id="my-deleg-from" name="starts_on" type="date" value="{{ old('starts_on', $today->toDateString()) }}" required>
            </div>
            <div class="field">
                <label for="my-deleg-until">Until</label>
                <input id="my-deleg-until" name="ends_on" type="date" value="{{ old('ends_on') }}" required>
            </div>
            <div class="field">
                <label for="my-deleg-note">Note (optional)</label>
                <input id="my-deleg-note" name="note" maxlength="200" value="{{ old('note') }}" placeholder="e.g. annual leave">
            </div>
            <p><button type="submit" class="primary">Name my delegate</button></p>
        </form>
    </div>
@endif
