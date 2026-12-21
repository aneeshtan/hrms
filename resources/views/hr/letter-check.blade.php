{{-- The public letter check (LetterCheckController), under the brand (App\Branding\Branding). The page around it is a plain
     public layout. --}}
@php($brand = app(\App\Branding\Branding::class))
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>Check a letter · {{ $brand->organisationName() }}</title>
<x-favicon />
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="{!! $brand->fontStylesheetUrl() !!}" rel="stylesheet">
<link rel="stylesheet" href="{{ asset('assets/css/public-page.css') }}?v={{ @filemtime(public_path('assets/css/public-page.css')) }}">
</head>
<body>
<main id="main">
    <div class="cp-wrap">
    <div class="cp-center cp-rate">
        <x-brand-logo :width="140" />
        <h1 class="cp-rate-title">Check a letter from {{ $brand->organisationName() }}</h1>

        @if ($letter)
            <p class="cp-sub" role="status"><strong>This letter is genuine.</strong></p>
            <p class="cp-sub">
                <strong>{{ $letter->type->heading() }}</strong><br>
                Issued to {{ $letter->user?->name }}<br>
                Reference {{ $letter->reference }}, issued on {{ $letter->issued_at->timezone($brand->timezone())->format('j F Y') }}<br>
                Addressed to {{ $letter->addressed_to ?: 'whom it may concern' }}
            </p>
            <p class="cp-rate-hint">Compare these details with the letter you hold. If they differ, the letter has been altered.</p>
        @elseif ($asked)
            <p class="cp-sub" role="alert"><strong>We have no letter with that code.</strong> Check the code at the foot of the letter and try again. If it still does not match, the letter was not issued by us.</p>
        @else
            <p class="cp-sub">Enter the verification code printed at the foot of the letter.</p>
        @endif

        <form method="get" action="{{ route('letter-check.show') }}" class="cp-rate-box">
            <label for="letter-code">Verification code</label>
            <input id="letter-code" name="code" type="text" maxlength="20" autocomplete="off" autocapitalize="characters" placeholder="XXXX-XXXX-XXXX" required>
            <button class="cp-btn" type="submit">Check letter</button>
        </form>
    </div>
    </div>
</main>
</body>
</html>
