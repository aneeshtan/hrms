{{-- Added to the staff file page: where the person's probation stands. The person sees the end date and, once
     confirmed, the day; their manager and HR also see an open decision and reach it from here. Expects $person, $own. --}}
@php
    $probationProfile = $person->employeeProfile;
    $probationReview = $probationProfile?->probationOpen()
        ? \App\Models\HrProbationReview::query()->where('user_id', $person->id)->where('status', '!=', \App\Models\HrProbationReview::DECIDED)->first()
        : null;
    $probationReviewer = $probationReview !== null && ! $own && app(\App\Hr\Probation\Probations::class)->canSee(auth()->user(), $probationReview->setRelation('user', $person));
@endphp
@if ($probationProfile?->probation_ends_on !== null)
    <div class="card" id="probation">
        <h2>Probation</h2>
        @if ($probationProfile->probation_outcome === 'confirmed')
            <p>Confirmed{{ $probationProfile->probation_confirmed_on ? ' on '.$probationProfile->probation_confirmed_on->format('j M Y') : '' }}.</p>
        @elseif ($probationProfile->probation_outcome === 'ended')
            <p>Ended on {{ $probationProfile->probation_ends_on->format('j M Y') }}.</p>
        @else
            <p>Ends on {{ $probationProfile->probation_ends_on->format('j M Y') }}@if ($probationProfile->probation_outcome === 'extended') (extended)@endif.</p>
        @endif
        @if ($probationReviewer)
            <p><a href="{{ route('hr.movements.probation.show', $probationReview) }}">{{ $probationReview->status === \App\Models\HrProbationReview::WAITING_HR ? 'Recommendation waiting for HR' : 'Waiting for a recommendation' }}</a></p>
        @endif
    </div>
@endif
