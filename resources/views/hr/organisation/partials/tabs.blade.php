{{-- The pages of Organisation, shown as tabs above each of them. A tab whose page is not built in is left out. --}}
@php
    $organisationTabs = array_filter([
        'hr.organisation.index' => 'Structure',
        'hr.organisation.positions.index' => 'Positions',
        'hr.organisation.assets.index' => 'Assets',
    ], fn (string $label, string $route): bool => \Illuminate\Support\Facades\Route::has($route), ARRAY_FILTER_USE_BOTH);
@endphp
@if (count($organisationTabs) > 1)
    @once
        @push('styles')
            <link rel="stylesheet" href="{{ asset('assets/css/hr-org.css') }}?v={{ @filemtime(public_path('assets/css/hr-org.css')) }}">
        @endpush
    @endonce
    <nav class="hr-tablist" aria-label="Organisation">
        @foreach ($organisationTabs as $tabRoute => $tabLabel)
            <a href="{{ route($tabRoute) }}" class="hr-tab" @if (request()->routeIs($tabRoute)) aria-current="page" @endif>{{ $tabLabel }}</a>
        @endforeach
    </nav>
@endif
