@props(['name', 'value' => null, 'currency' => 'USD', 'currencyFrom' => null, 'negative' => false])
@php
    $plain = str_replace([',', ' ', '$'], '', (string) $value);
    $moneyValue = $value === null || $value === '' ? '' : (is_numeric($plain) ? number_format((float) $plain, 2) : $value);
    $moneyCode = $currency === null || $currency === '' ? null : ($currency === 'USD' ? '$' : $currency);
@endphp
{{-- A money amount typed with thousands separators (1,250.00): hr-people.js formats while typing, and the hr.money
     middleware reads the fields listed in _money[] back as plain numbers. --}}
<span class="hr-money">
    @if ($moneyCode !== null || $currencyFrom)
        <span class="hr-money-code" aria-hidden="true" @if ($currencyFrom) data-money-currency-from="{{ $currencyFrom }}" @endif>{{ $moneyCode }}</span>
    @endif
    <input type="text" inputmode="decimal" autocomplete="off" spellcheck="false" data-money-input @if ($negative) data-money-negative @endif name="{{ $name }}" value="{{ $moneyValue }}" {{ $attributes }}>
    <input type="hidden" name="_money[]" value="{{ $name }}">
</span>
