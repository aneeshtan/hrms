{{-- What a trip is entitled to under the travel policy, and whether the class asked for is above it. --}}
@php $e = $entitlements[$trip->id] ?? null; @endphp
@if ($e !== null)
    @if ($e['missing'])
        <div class="muted">{{ $e['missing'] }}</div>
    @else
        <div>Per diem ${{ number_format($e['per_diem_rate'], 2) }} × {{ $e['days'] }} {{ $e['days'] === 1 ? 'day' : 'days' }} = <strong>${{ number_format($e['per_diem_total'], 2) }}</strong></div>
        <div>Hotel up to ${{ number_format($e['hotel_cap'], 2) }} × {{ $e['nights'] }} {{ $e['nights'] === 1 ? 'night' : 'nights' }} = <strong>${{ number_format($e['hotel_total'], 2) }}</strong></div>
        <div class="muted">{{ $e['zone']?->name }} · band {{ $e['band']?->name }}</div>
    @endif
    <div>Class allowed: {{ $e['class_label'] }}</div>
    @if ($e['above'])
        <span class="pill pill-red">{{ $trip->classLabel() }} asked for: above the policy, needs the department head's approval</span>
    @endif
@endif
