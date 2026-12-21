@php use App\Models\HrPip; @endphp
<x-layouts.app title="Improvement plan">
    @include('hr.partials.nav')
    <p><a href="{{ route('hr.performance.index') }}">Back to Performance</a></p>
    <h1>Improvement plan: {{ $pip->user->name }}</h1>
    <p class="muted">Seen only by HR, {{ $pip->user->name }} and their manager and second-level manager. Each look by anyone else than {{ $pip->user->name }} is written to the audit log.</p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    <div class="card">
        <p>
            <span class="pill pill-{{ $pip->outcome === 'completed' ? 'green' : ($pip->outcome === 'not_met' ? 'red' : 'amber') }}">{{ $pip->outcomeLabel() }}</span>
            Started {{ $pip->created_at?->format('j M Y') }}@if ($pip->appraisal?->cycle), after {{ $pip->appraisal->cycle->name }}@endif.
        </p>
        <h2>Objectives</h2>
        <p style="white-space:pre-line">{{ $pip->objectives }}</p>
        <h2>Support</h2>
        <p style="white-space:pre-line">{{ $pip->support ?? 'None written yet.' }}</p>
        <h2>Review dates</h2>
        <p>{{ collect($pip->review_dates ?? [])->map(fn (string $date): string => \Carbon\CarbonImmutable::parse($date)->format('j M Y'))->implode(', ') ?: 'None set.' }}</p>
        @if ($pip->outcome_note)
            <h2>Outcome</h2>
            <p style="white-space:pre-line">{{ $pip->outcome_note }}</p>
        @endif
    </div>

    @if ($canUpdate)
        <div class="card">
            <h2>Update the plan</h2>
            <form method="POST" action="{{ route('hr.performance.pips.update', $pip) }}">
                @csrf @method('PUT')
                <div class="field">
                    <label for="pip-outcome">Outcome</label>
                    <select id="pip-outcome" name="outcome">
                        @foreach (HrPip::OUTCOMES as $key => $label)
                            <option value="{{ $key }}" @selected($pip->outcome === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field"><label for="pip-outcome-note">Outcome note</label><textarea id="pip-outcome-note" name="outcome_note" rows="3" maxlength="3000" class="hrc-input" style="width:100%">{{ $pip->outcome_note }}</textarea></div>
                <div class="field"><label for="pip-support-update">Support</label><textarea id="pip-support-update" name="support" rows="2" maxlength="3000" class="hrc-input" style="width:100%">{{ $pip->support }}</textarea></div>
                <div class="fields">
                    @for ($review = 0; $review < 3; $review++)
                        <div class="field"><label for="pip-review-update-{{ $review }}">Review date {{ $review + 1 }}</label><input id="pip-review-update-{{ $review }}" type="date" name="review_dates[]" value="{{ ($pip->review_dates ?? [])[$review] ?? '' }}"></div>
                    @endfor
                </div>
                <button type="submit" class="primary">Save</button>
            </form>
        </div>
    @endif
</x-layouts.app>
