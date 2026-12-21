@php($brand = app(\App\Branding\Branding::class))
{{-- The manifest is made per brand, at an address without a file extension. --}}
<link rel="manifest" href="{{ route('brand.manifest') }}">
<meta name="theme-color" content="{{ $brand->themeColour() }}">
<meta name="application-name" content="{{ $brand->productName() }}">
<meta name="apple-mobile-web-app-title" content="{{ $brand->shortName() }}">
<meta name="mobile-web-app-capable" content="yes">
