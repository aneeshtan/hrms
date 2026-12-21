@props(['width' => 120, 'alt' => null])
{{-- The brand's lockup (App\Branding\Branding): the light-surface file, and the white file when the page is in dark
     mode. A brand without a lockup shows its name instead. --}}
@php($brand = app(\App\Branding\Branding::class))
@if ($brand->logoLockupOnLightUrl() !== '')
<picture>
    @if ($brand->logoLockupUrl() !== '')<source media="(prefers-color-scheme: dark)" srcset="{{ $brand->logoLockupUrl() }}">@endif
    <img src="{{ $brand->logoLockupOnLightUrl() }}" alt="{{ $alt ?? $brand->organisationName() }}" width="{{ $width }}" height="{{ (int) round($width / 8) }}" {{ $attributes }}>
</picture>
@else
<strong {{ $attributes }}>{{ $alt ?? $brand->productName() }}</strong>
@endif
