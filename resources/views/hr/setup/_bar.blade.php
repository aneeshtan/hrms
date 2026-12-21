{{-- Shown on the HR pages after someone leaves the setup guide to do a step, so one click brings them back to it. --}}
@php $setupStep = session(\App\Hr\Setup\SetupGuide::SESSION); @endphp
@if (is_string($setupStep) && auth()->user()->can(\App\Hr\HrAccess::PERMISSION) && app(\App\Hr\Setup\SetupGuide::class)->has($setupStep))
    @php $setupLabel = app(\App\Hr\Setup\SetupGuide::class)->label($setupStep); @endphp
    <div class="hr-setup-bar" role="note" data-setup-bar>
        <p><strong>{{ $setupLabel['title'] }}</strong> <span>Step {{ $setupLabel['number'] }} of {{ $setupLabel['total'] }} in the setup guide</span></p>
        <a class="hr-button" href="{{ route('hr.setup.index', ['step' => $setupStep]) }}">Back to the guide</a>
    </div>
@endif
