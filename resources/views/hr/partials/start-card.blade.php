{{-- On the Overview while the person's own record still needs something from them: how far they are and the next step. --}}
@php
    $myStart = app(\App\Hr\Welcome\MyStart::class);
    $myStartSteps = $myStart->steps(auth()->user());
    $myStartNext = $myStart->next($myStartSteps);
@endphp
@if ($myStartNext !== null)
    <div class="card hr-setup-card" id="getting-started">
        <div>
            <h2>Finish setting up your record</h2>
            <p>{{ $myStartSteps->where('state', 'done')->count() }} of {{ $myStartSteps->count() }} steps done. Next: {{ $myStartNext['title'] }}.</p>
        </div>
        <a class="hr-button hr-button-primary" href="{{ route('hr.welcome') }}">Continue</a>
    </div>
@endif
