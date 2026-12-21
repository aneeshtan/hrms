{{-- A nationality drop-down, searchable by hr-people.js. With $shared the list comes from one template on the page (#hr-nationality-options), for pages that repeat the field. --}}
@php
    $shared ??= false;
    $chosen = filled($current) ? collect(\App\Models\EmployeeProfile::NATIONALITIES)->first(fn (string $name): bool => mb_strtolower($name) === mb_strtolower(trim($current)), $current) : null;
@endphp
<select id="{{ $id }}" name="nationality" data-search data-placeholder="Type to search, e.g. Indian" @if ($shared) data-options-from="#hr-nationality-options" @endif>
    <option value="">Not recorded</option>
    @foreach ($shared ? array_filter([$chosen]) : \App\Models\EmployeeProfile::nationalitiesFor($chosen) as $name)
        <option value="{{ $name }}" @selected($name === $chosen)>{{ $name }}</option>
    @endforeach
</select>
