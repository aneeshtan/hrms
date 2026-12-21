{{-- The pages of Reports as tabs: the ready-made figures, the dashboard and the reports people build. --}}
@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/css/hr-reports.css') }}?v={{ @filemtime(public_path('assets/css/hr-reports.css')) }}">
@endpush
<nav class="hr-tablist" aria-label="Reports">
    <a href="{{ route('hr.reports.index') }}" class="hr-tab" @if ($current === 'figures') aria-current="page" @endif>Figures</a>
    <a href="{{ route('hr.reports.dashboard') }}" class="hr-tab" @if ($current === 'dashboard') aria-current="page" @endif>Dashboard</a>
    <a href="{{ route('hr.reports.custom.index') }}" class="hr-tab" @if ($current === 'custom') aria-current="page" @endif>My reports</a>
</nav>
