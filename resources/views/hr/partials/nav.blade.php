{{-- The links between the pages of the People area, grouped under their headings, shown at the top of each page.
     Also loads the area's styles and the script that makes its forms quicker to fill (searchable pickers, the leave
     day counter, tabs within a page). A page passes hrLinks false to load those without the links. --}}
@php $hrGroups = app(\App\Hr\HrPages::class)->groupedFor(auth()->user()); @endphp
@once
    @push('styles')
        <link rel="stylesheet" href="{{ asset('assets/css/hr-people.css') }}?v={{ @filemtime(public_path('assets/css/hr-people.css')) }}">
    @endpush
    <script defer src="{{ asset('assets/js/hr-people.js') }}?v={{ @filemtime(public_path('assets/js/hr-people.js')) }}"></script>
@endonce
@if (($hrLinks ?? true) && array_sum(array_map(fn (array $group): int => count($group['pages']), $hrGroups)) > 1)
    <nav class="hr-nav" aria-label="People pages" data-hr-nav>
        @foreach ($hrGroups as $groupKey => $group)
            <div class="hr-nav-group" role="group" aria-labelledby="hr-nav-{{ $groupKey }}">
                <span class="hr-nav-label" id="hr-nav-{{ $groupKey }}">{{ $group['label'] }}</span>
                <ul>
                    @foreach ($group['pages'] as $hrPage)
                        <li><a href="{{ \App\Hr\HrPages::url($hrPage, auth()->user()) }}" @if (\App\Hr\HrPages::isHere($hrPage, auth()->user())) aria-current="page" @endif>{{ $hrPage['label'] }}</a></li>
                    @endforeach
                </ul>
            </div>
        @endforeach
    </nav>
@endif
@include('hr.setup._bar')
