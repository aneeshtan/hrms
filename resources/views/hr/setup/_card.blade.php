{{-- On HR Centre while steps are still open: how far the setup is and the next step. --}}
@php
    $setupGuide = app(\App\Hr\Setup\SetupGuide::class);
    $setupSteps = $setupGuide->steps();
    $setupNext = $setupGuide->next($setupSteps, auth()->user());
@endphp
@if ($setupNext !== null)
    <div class="card hr-setup-card" data-setup-card>
        <div>
            <h2>Setting up HR Centre</h2>
            <p>{{ $setupSteps->where('state', 'done')->count() }} of {{ $setupSteps->count() }} steps done. Next: {{ $setupNext['title'] }}.</p>
        </div>
        <a class="hr-button hr-button-primary" href="{{ route('hr.setup.index') }}">Continue setup</a>
    </div>
@endif
