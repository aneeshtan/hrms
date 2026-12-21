@php
    use App\Hr\Rewards\RewardLetters;
    use App\Models\HrRewardLetter;

    $set = $templates[$country] ?? $templates[RewardLetters::DEFAULT_COUNTRY];
@endphp
<x-layouts.app title="Reward letters">
    @include('hr.rewards.partials.top', ['heading' => 'Increment, promotion and bonus letters', 'intro' => 'Once a review is finalised or a bonus approved, draft a letter for each person from their country\'s template. Someone other than the person who drafted or last edited a letter issues it, and a letter is not issued while any {placeholder} or [bracket] is left. People download their letter from their own file.'])

    <div class="card" id="prepare">
        <h2>Draft letters</h2>
        @if ($reviews->isEmpty() && $runs->isEmpty())
            <p class="muted">No review is finalised and no bonus approved yet.</p>
        @else
            <form method="POST" action="{{ route('hr.rewards.letters.prepare') }}">
                @csrf
                <div class="fields">
                    <div class="field">
                        <label for="letter-source">For</label>
                        <select id="letter-source" name="source" required>
                            @foreach ($reviews as $review)<option value="review:{{ $review->id }}">{{ $review->name }}</option>@endforeach
                            @foreach ($runs as $run)<option value="bonus:{{ $run->id }}">Bonus {{ $run->year }}</option>@endforeach
                        </select>
                    </div>
                </div>
                <p class="meta">People who already have a letter for it are skipped.</p>
                <button type="submit" class="primary">Draft the letters</button>
            </form>
        @endif
    </div>

    <div class="card" id="drafts">
        <h2>Drafts waiting to be issued ({{ $drafts->total() }})</h2>
        @if ($drafts->isEmpty())
            <p class="muted">Nothing is waiting.</p>
        @else
            <form method="POST" action="{{ route('hr.rewards.letters.issue-all') }}" data-confirm="Issue every draft you did not draft or edit yourself? Each person is told in the bell.">
                @csrf
                <button type="submit" class="primary">Issue all I may issue</button>
            </form>
            @foreach ($drafts as $letter)
                <details id="letter-{{ $letter->id }}">
                    <summary>{{ $letter->kindLabel() }} for {{ $letter->user?->name }} <span class="meta">drafted by {{ $letter->preparer?->name ?? '—' }}</span></summary>
                    @if ($letter->user_id === $viewer->id)
                        <p class="meta">This is your own letter, so someone else handles it.</p>
                    @else
                        <form method="POST" action="{{ route('hr.rewards.letters.update', $letter) }}">
                            @csrf @method('PUT')
                            <input type="hidden" name="action" value="save">
                            <div class="field"><label for="body-{{ $letter->id }}">Text</label><textarea id="body-{{ $letter->id }}" name="body" rows="10" maxlength="10000">{{ $letter->body }}</textarea></div>
                            <button type="submit">Save the text</button>
                        </form>
                        @if ($letter->prepared_by !== $viewer->id)
                            <form method="POST" action="{{ route('hr.rewards.letters.update', $letter) }}" data-confirm="Issue this letter to {{ $letter->user?->name }}?">
                                @csrf @method('PUT')
                                <input type="hidden" name="action" value="issue">
                                <button type="submit" class="primary">Issue</button>
                            </form>
                        @else
                            <p class="meta">You drafted or last edited this letter, so someone else issues it.</p>
                        @endif
                    @endif
                </details>
            @endforeach
            @include('hr.rewards.partials.pager', ['rows' => $drafts])
        @endif
    </div>

    <div class="card" id="issued">
        <h2>Issued</h2>
        @if ($issued->isEmpty())
            <p class="muted">No letters are issued yet.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Reference</th><th>Letter</th><th>For</th><th>Issued</th><th>By</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($issued as $letter)
                            <tr>
                                <td>{{ $letter->reference }}</td>
                                <td>{{ $letter->kindLabel() }}</td>
                                <td>{{ $letter->user?->name }}</td>
                                <td>{{ $letter->issued_at?->format('j M Y') }}</td>
                                <td>{{ $letter->issuer?->name ?? '—' }}</td>
                                <td><a href="{{ route('hr.rewards.letters.download', $letter) }}">Download</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @include('hr.rewards.partials.pager', ['rows' => $issued])
            </div>
        @endif
    </div>

    <div class="card" id="templates">
        <h2>Templates</h2>
        <p class="meta">
            Placeholders: @foreach (RewardLetters::PLACEHOLDERS as $placeholder){{ '{'.$placeholder.'}' }}@if (! $loop->last), @endif @endforeach.
            A country without its own templates uses the default ones.
            Countries with their own: {{ implode(', ', array_diff(array_keys($templates), [RewardLetters::DEFAULT_COUNTRY])) ?: 'none' }}.
        </p>
        <form method="GET" action="{{ route('hr.rewards.letters.index') }}">
            <div class="fields">
                <div class="field"><label for="tpl-pick">Show templates of (two-letter code, or default)</label><input id="tpl-pick" name="country" maxlength="7" value="{{ strtolower($country) === 'default' ? 'default' : $country }}"></div>
            </div>
            <button type="submit">Show</button>
        </form>
        <form method="POST" action="{{ route('hr.rewards.letters.templates') }}">
            @csrf @method('PUT')
            <input type="hidden" name="country" value="{{ strtolower($country) === 'default' ? 'default' : $country }}">
            @foreach (RewardLetters::PARTS as $part => $label)
                <div class="field"><label for="tpl-{{ $part }}">{{ $label }}</label><textarea id="tpl-{{ $part }}" name="parts[{{ $part }}]" rows="5" maxlength="5000">{{ $set[$part] }}</textarea></div>
            @endforeach
            <button type="submit" class="primary">Save templates for {{ strtolower($country) === 'default' ? 'the default' : $country }}</button>
        </form>
    </div>
</x-layouts.app>
