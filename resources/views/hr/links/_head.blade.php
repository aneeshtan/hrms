{{-- Shared by the Linked installs pages, after their heading: their styles, the status line and form errors. --}}
@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/css/hr-integrations.css') }}?v={{ @filemtime(public_path('assets/css/hr-integrations.css')) }}">
    <link rel="stylesheet" href="{{ asset('assets/css/hr-links.css') }}?v={{ @filemtime(public_path('assets/css/hr-links.css')) }}">
@endpush
@if (session('hr_status'))
    <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
@endif
@if ($errors->any())
    <ul class="errors" role="alert">
        @foreach ($errors->all() as $message)
            <li>{{ $message }}</li>
        @endforeach
    </ul>
@endif
