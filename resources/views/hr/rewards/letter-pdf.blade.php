<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $letter->kindLabel() }} {{ $letter->reference }}</title>
    <style>
        {!! \App\Documents\Letterhead::styles() !!}
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 11pt; line-height: 1.55; color: #0d0141; }
        .small { font-size: 8.5pt; color: #6b6590; }
        .meta { margin-bottom: 22px; }
        h1 { font-size: 14pt; text-align: center; text-transform: uppercase; letter-spacing: 1px; margin: 26px 0 22px; }
        p { margin: 0 0 12px; text-align: justify; }
        .sign { margin-top: 46px; }
        .foot { position: fixed; bottom: -10mm; left: 0; right: 0; font-size: 7.5pt; line-height: 1.4; }
    </style>
</head>
<body>
    {!! \App\Documents\Letterhead::marks() !!}

    <div class="meta">
        <div>Date: {{ $letter->issued_at?->timezone(app(\App\Branding\Branding::class)->timezone())->format('j F Y') }}</div>
        <div>Reference: {{ $letter->reference }}</div>
        <div>Private and confidential</div>
    </div>

    <h1>{{ $letter->kindLabel() }}</h1>

    @foreach ($paragraphs as $paragraph)
        <p>{!! nl2br(e(trim($paragraph))) !!}</p>
    @endforeach

    <div class="sign">
        <div>For {{ app(\App\Branding\Branding::class)->organisationName() }},</div>
        <br><br>
        <div><strong>{{ $letter->issuer?->name ?? 'Human Resources' }}</strong></div>
        <div>Human Resources</div>
    </div>

    <div class="foot small">Reference {{ $letter->reference }} · issued to {{ $letter->user?->name }}.</div>
</body>
</html>
