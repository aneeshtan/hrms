{{-- The kind, method, rate and how often of a pay component HR defines. Expects $component (or null) and $key. --}}
@php
    use App\Models\HrPayComponent;
@endphp
<div class="field">
    <label for="c-kind-{{ $key }}">Kind</label>
    <select id="c-kind-{{ $key }}" name="kind">
        @foreach (HrPayComponent::KINDS as $value => $label)
            <option value="{{ $value }}" @selected(($component?->kind ?? old('kind')) === $value)>{{ $label }}</option>
        @endforeach
    </select>
</div>
<div class="field">
    <label for="c-method-{{ $key }}">Amount</label>
    <select id="c-method-{{ $key }}" name="method">
        @foreach (HrPayComponent::METHODS as $value => $label)
            @continue($value === HrPayComponent::HOURLY)
            <option value="{{ $value }}" @selected(($component?->method ?? old('method')) === $value)>{{ $label }}</option>
        @endforeach
    </select>
</div>
<div class="field"><label for="c-rate-{{ $key }}">Percentage, for a percentage</label><input id="c-rate-{{ $key }}" name="rate" type="number" step="0.01" min="0" max="100" value="{{ $component?->rate === null ? old('rate') : (float) $component->rate }}"></div>
<div class="field">
    <label for="c-recurrence-{{ $key }}">How often</label>
    <select id="c-recurrence-{{ $key }}" name="recurrence">
        @foreach (HrPayComponent::RECURRENCES as $value => $label)
            <option value="{{ $value }}" @selected(($component?->recurrence ?? old('recurrence')) === $value)>{{ $label }}</option>
        @endforeach
    </select>
</div>
