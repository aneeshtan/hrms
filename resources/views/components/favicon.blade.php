@php($brandFavicon = app(\App\Branding\Branding::class)->faviconUrl())
@if ($brandFavicon !== null)
<link rel="icon" type="image/png" href="{{ $brandFavicon }}" sizes="any">
<link rel="apple-touch-icon" href="{{ $brandFavicon }}">
@else
{{-- A brand without an icon of its own: its first letter on its main colour, drawn here. --}}
<link rel="icon" type="image/svg+xml" href="{{ app(\App\Branding\Branding::class)->letterIconDataUri() }}" sizes="any">
@endif
