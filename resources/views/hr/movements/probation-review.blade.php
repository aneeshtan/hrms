{{-- One probation decision (App\Hr\Probation\Probations): the manager's recommendation, then HR's approval. The
     person never sees this page. --}}
@php use App\Models\HrProbationReview; @endphp
<x-layouts.app title="Probation: {{ $person->name }}">
    @include('hr.partials.nav')
    @push('styles')
        <link rel="stylesheet" href="{{ asset('assets/css/hr-org.css') }}?v={{ @filemtime(public_path('assets/css/hr-org.css')) }}">
    @endpush
    <h1>Probation: {{ $person->name }}</h1>
    <p class="muted">
        {{ $profile?->designation ?? '' }}@if ($profile?->company) · {{ $profile->company->name }}@endif
        · Joined {{ $profile?->joined_on?->format('j M Y') ?? 'not recorded' }}
        · Probation ends {{ $profile?->probation_ends_on?->format('j M Y') ?? $review->ends_on->format('j M Y') }}
        @if ($latestEnd) · It may run until {{ $latestEnd->format('j M Y') }} at most @endif
    </p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error') || $errors->any())
        <ul class="errors" role="alert">
            @if (session('hr_error'))<li>{{ session('hr_error') }}</li>@endif
            @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    @endif

    <div class="card" id="review">
        <h2>{{ HrProbationReview::STATUSES[$review->status] }}</h2>

        @if ($review->recommendation)
            <dl class="hr-facts">
                <dt>Recommended</dt>
                <dd><strong>{{ HrProbationReview::RECOMMENDATIONS[$review->recommendation] }}</strong>@if ($review->extend_to) to {{ $review->extend_to->format('j M Y') }}@endif, by {{ $review->recommender?->name }} on {{ $review->recommended_at?->format('j M Y') }}</dd>
                @if ($review->reason)<dt>Reason</dt><dd>{{ $review->reason }}</dd>@endif
                @if ($review->status === HrProbationReview::DECIDED)
                    <dt>Approved</dt><dd>by {{ $review->decider?->name }} on {{ $review->decided_at?->format('j M Y') }}@if ($review->decision_note): {{ $review->decision_note }}@endif</dd>
                @endif
            </dl>
        @elseif ($review->decision_note)
            <p>Sent back: {{ $review->decision_note }}</p>
        @endif

        @if ($canRecommend)
            <form method="POST" action="{{ route('hr.movements.probation.recommend', $review) }}">
                @csrf
                <fieldset>
                    <legend>Your recommendation</legend>
                    @foreach (HrProbationReview::RECOMMENDATIONS as $value => $label)
                        <label><input type="radio" name="recommendation" value="{{ $value }}" required @checked(old('recommendation') === $value)> {{ $label }}</label>
                    @endforeach
                </fieldset>
                <div class="fields">
                    <div class="field"><label for="probation-extend-to">New end date, if you extend</label><input id="probation-extend-to" name="extend_to" type="date" value="{{ old('extend_to') }}" @if ($latestEnd) max="{{ $latestEnd->toDateString() }}" @endif></div>
                    <div class="field"><label for="probation-reason">Reason (needed to extend or not confirm)</label><textarea id="probation-reason" name="reason" rows="3" maxlength="500" class="hrc-input">{{ old('reason') }}</textarea></div>
                </div>
                <button type="submit" class="primary">Send to HR</button>
            </form>
            <p class="meta">HR approves it; someone other than you if you are in HR. Not confirming leads HR to prepare the exit; the system never tells the person.</p>
        @elseif ($review->status === HrProbationReview::WAITING_MANAGER)
            <p class="muted">Waiting for {{ $person->reportsTo?->name ?? 'HR' }} to recommend.</p>
        @endif

        @if ($canApprove)
            <form method="POST" action="{{ route('hr.movements.probation.approve', $review) }}">
                @csrf
                <div class="field"><label for="probation-note">Note (optional)</label><input id="probation-note" name="note" maxlength="300"></div>
                <button type="submit" class="primary">Approve: {{ mb_strtolower(HrProbationReview::RECOMMENDATIONS[$review->recommendation]) }}</button>
            </form>
            <details class="hr-action">
                <summary>Send it back</summary>
                <form method="POST" action="{{ route('hr.movements.probation.send-back', $review) }}">
                    @csrf
                    <div class="field"><label for="probation-back">Why</label><input id="probation-back" name="note" maxlength="300" required></div>
                    <button type="submit">Send back</button>
                </form>
            </details>
        @elseif ($review->status === HrProbationReview::WAITING_HR && $isHr)
            <p class="muted">You recommended this, so someone else in HR approves it.</p>
        @endif

        @if ($review->status === HrProbationReview::DECIDED && $review->recommendation === HrProbationReview::END && $isHr)
            <p><a href="{{ route('hr.exits.index', ['member' => $person->id, 'kind' => 'probation_failure']) }}#terminate">Prepare the exit: probation not passed</a></p>
        @endif
    </div>

    @if ($earlier->isNotEmpty())
        <div class="card">
            <h2>Earlier rounds</h2>
            <ul>
                @foreach ($earlier as $round)
                    <li>Ending {{ $round->ends_on->format('j M Y') }}: {{ $round->recommendation ? HrProbationReview::RECOMMENDATIONS[$round->recommendation] : 'no recommendation' }}@if ($round->extend_to) to {{ $round->extend_to->format('j M Y') }}@endif · {{ HrProbationReview::STATUSES[$round->status] }}@if ($round->decider) by {{ $round->decider->name }}@endif</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($isHr)
        <p><a href="{{ route('hr.movements.probation.index') }}">All probations ending soon</a></p>
    @endif
</x-layouts.app>
