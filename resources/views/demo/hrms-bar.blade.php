{{-- The strip across the top of every page of the HRMS demo: who the visitor is signed in as, and a way to switch. --}}
@php($demoPersona = \App\Demo\HrmsDemo::personaOf(auth()->user()))
@if ($demoPersona !== null)
    <div class="hr-demo-bar" role="status">
        <span><strong>Demonstration.</strong> Signed in as {{ $demoPersona['title'] }}@if ($demoPersona['sees'] !== ''): {{ lcfirst($demoPersona['sees']) }}@endif</span>
        <a href="{{ route('demo.hrms.enter') }}">Switch person</a>
    </div>
@endif
