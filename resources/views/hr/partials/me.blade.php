{{-- The signed-in person at the top of their HR pages. --}}
@php
    $me = auth()->user()->loadMissing('employeeProfile.company', 'department:id,name');
    $about = array_filter([$me->employeeProfile?->designation, $me->department?->name, $me->employeeProfile?->company?->name]);
@endphp
<div class="hr-me">
    <div class="hr-me-text">
        <strong>{{ $me->name }}</strong>
        @if ($about !== [])<span class="muted">{{ implode(', ', $about) }}</span>@endif
    </div>
</div>
