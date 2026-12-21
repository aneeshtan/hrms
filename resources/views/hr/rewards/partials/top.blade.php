{{-- The top of every Rewards page: the People links, the Rewards links and any message. Expects $heading and $intro. --}}
@include('hr.partials.nav')
<h1>{{ $heading }}</h1>
<p class="muted">{{ $intro }}</p>
<nav class="row" aria-label="Rewards pages" style="gap:6px;flex-wrap:wrap;margin-bottom:12px">
    @foreach (['hr.rewards.index' => 'Ranges, review and bonus', 'hr.rewards.pay-position' => 'Pay against range', 'hr.rewards.benefits' => 'Allowances and benefits', 'hr.rewards.letters.index' => 'Letters', 'hr.rewards.jobs' => 'Job evaluation'] as $rewardsRoute => $rewardsLabel)
        <a href="{{ route($rewardsRoute) }}" class="pill {{ request()->routeIs($rewardsRoute) ? 'pill-blue' : 'pill-gray' }}" @if (request()->routeIs($rewardsRoute)) aria-current="page" @endif>{{ $rewardsLabel }}</a>
    @endforeach
</nav>

@if (session('hr_status'))
    <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
@endif
@if (session('hr_error'))
    <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
@endif
