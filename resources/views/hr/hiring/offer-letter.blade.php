<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Offer of employment</title>
    <style>
        {!! \App\Documents\Letterhead::styles() !!}
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 11pt; line-height: 1.55; color: #0d0141; }
        .small { font-size: 8.5pt; color: #6b6590; }
        .meta { margin-bottom: 22px; }
        h1 { font-size: 14pt; text-align: center; text-transform: uppercase; letter-spacing: 1px; margin: 26px 0 22px; }
        p { margin: 0 0 12px; text-align: justify; }
        h2 { font-size: 11.5pt; margin: 20px 0 8px; page-break-after: avoid; }
        .sign { margin-top: 46px; }
        .accept { margin-top: 40px; border-top: 1px solid #c1c0d1; padding-top: 12px; }
    </style>
</head>
<body>
    {!! \App\Documents\Letterhead::marks() !!}

    <div class="meta">
        <div>Date: {{ ($offer->sent_at ?? now())->timezone(app(\App\Branding\Branding::class)->timezone())->format('j F Y') }}</div>
        <div>To: {{ $offer->application?->candidate?->name }}</div>
    </div>

    <h1>Offer of employment</h1>

    @foreach ($paragraphs as $paragraph)
        @php $line = trim($paragraph); @endphp
        {{-- A short line on its own, with no closing punctuation, is a heading. --}}
        @if (! str_contains($line, "\n") && mb_strlen($line) <= 60 && ! preg_match('/[.,:;!?]$/u', $line))
            <h2>{{ $line }}</h2>
        @else
            <p>{!! nl2br(e($line)) !!}</p>
        @endif
    @endforeach

    <div class="sign">
        <div>For {{ $offer->company?->name ?? app(\App\Branding\Branding::class)->organisationName() }},</div>
        <br><br>
        <div><strong>Human Resources</strong></div>
    </div>

    <div class="accept">
        <div>I accept this offer.</div>
        <br><br>
        <div>Signature: ______________________ &nbsp; Date: ______________</div>
    </div>
</body>
</html>
