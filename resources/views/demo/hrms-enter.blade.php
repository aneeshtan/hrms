@php($nonce = \Illuminate\Support\Facades\Vite::cspNonce())
@php($brand = app(\App\Branding\Branding::class))
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>Choose who to sign in as · {{ $brand->productName() }}</title>
    <x-favicon />
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="{!! $brand->fontStylesheetUrl('400;500;600;700') !!}" rel="stylesheet">
    <style nonce="{{ $nonce }}">
        :root { --ink: #0f1f1a; --brand: #08805e; --brand-dark: #066a4d; --accent: #7fd6b8; --page: #eff1ee; --line: #c5ccc6; --body: #33423d; --muted: #5e6b66; }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        html { -webkit-text-size-adjust: 100%; }
        body { font-family: 'Asap', system-ui, -apple-system, 'Segoe UI', sans-serif; color: var(--body); background: var(--page); font-size: 16px; line-height: 1.5; min-height: 100vh; }
        .demo { display: grid; grid-template-columns: minmax(300px, 5fr) 7fr; min-height: 100vh; }
        .demo-cover { background: var(--brand-dark); color: #fff; padding: 48px 44px; display: flex; flex-direction: column; gap: 28px; }
        .demo-cover img { display: block; height: 22px; width: auto; align-self: flex-start; }
        .demo-cover h1 { font-size: 34px; line-height: 1.15; font-weight: 600; letter-spacing: -.01em; margin-top: auto; }
        .demo-cover p { color: #d6ebe2; max-width: 38ch; }
        .demo-facts { list-style: none; display: grid; grid-template-columns: repeat(3, auto); gap: 8px 28px; justify-content: start; border-top: 1px solid rgba(255, 255, 255, .18); padding-top: 22px; margin-bottom: auto; }
        .demo-facts strong { display: block; font-size: 26px; font-weight: 600; color: #fff; font-variant-numeric: tabular-nums; }
        .demo-facts span { font-size: 13px; color: #bfe0d2; }
        .demo-note { font-size: 13px; color: #bfe0d2; }
        .demo-main { padding: 48px 44px; max-width: 760px; }
        .demo-main h2 { font-size: 22px; font-weight: 600; color: var(--ink); }
        .demo-main > p { margin: 6px 0 26px; color: var(--muted); }
        .demo-code { margin-bottom: 26px; }
        .demo-code label { display: block; font-weight: 600; color: var(--ink); margin-bottom: 6px; }
        .demo-code input { font: inherit; width: 100%; max-width: 320px; padding: 11px 12px; border: 1px solid var(--line); background: #fff; color: var(--ink); }
        .demo-code input:focus-visible, .demo-persona:focus-visible { outline: 3px solid var(--brand); outline-offset: 2px; }
        .demo-error { color: #a4262c; font-size: 14px; margin-top: 6px; }
        .demo-personas { list-style: none; display: grid; gap: 10px; }
        .demo-persona { display: grid; grid-template-columns: 1fr auto; align-items: center; gap: 4px 18px; width: 100%; text-align: left; font: inherit; color: inherit; background: #fff; border: 1px solid var(--line); padding: 16px 18px; cursor: pointer; transition: border-color .12s ease, background-color .12s ease; }
        .demo-persona:hover { border-color: var(--brand); background: #f6f7f5; }
        .demo-persona strong { font-size: 17px; font-weight: 600; color: var(--ink); }
        .demo-persona span { grid-column: 1; font-size: 14px; color: var(--muted); }
        .demo-persona em { grid-row: 1 / span 2; grid-column: 2; font-style: normal; font-weight: 600; font-size: 14px; color: var(--brand); white-space: nowrap; }
        .demo-persona.is-current { border-color: var(--brand); }
        .demo-foot { margin-top: 26px; font-size: 13px; color: var(--muted); }
        @media (max-width: 860px) {
            .demo { grid-template-columns: 1fr; }
            .demo-cover { padding: 28px 22px; gap: 18px; }
            .demo-cover h1 { font-size: 26px; margin-top: 8px; }
            .demo-facts { margin-bottom: 0; }
            .demo-main { padding: 28px 22px; }
        }
        @media (prefers-reduced-motion: reduce) { .demo-persona { transition: none; } }
    </style>
</head>
<body>
<div class="demo">
    <div class="demo-cover">
        @if ($brand->logoLockupUrl() !== '')
            <img src="{{ $brand->logoLockupUrl() }}" alt="{{ $brand->organisationName() }}">
        @endif
        <h1>One HR system for every company in the group.</h1>
        <p>This is a working demonstration on sample data. The name, logo and colours are a made-up client's: yours replace them.</p>
        <ul class="demo-facts">
            <li><strong>2,000</strong><span>people</span></li>
            <li><strong>6</strong><span>countries</span></li>
            <li><strong>25</strong><span>companies and branches</span></li>
        </ul>
        <p class="demo-note">Everyone here is fictional. Changes you make are cleared when the demonstration is reset.</p>
    </div>
    <main class="demo-main">
        <h2>Choose who to sign in as</h2>
        <p>Each person sees only their own part of the group. Switch at any time from the bar at the top.</p>

        <form method="POST" action="{{ route('demo.hrms.sign-in') }}">
            @csrf
            @if ($needsCode)
                <div class="demo-code">
                    <label for="demo-code">Access code</label>
                    <input id="demo-code" name="code" type="password" autocomplete="off" required autofocus>
                    @error('code')<p class="demo-error" role="alert">{{ $message }}</p>@enderror
                </div>
            @endif
            @error('persona')<p class="demo-error" role="alert">{{ $message }}</p>@enderror
            <ul class="demo-personas">
                @foreach ($personas as $key => $persona)
                    <li>
                        <button type="submit" name="persona" value="{{ $key }}" @class(['demo-persona', 'is-current' => ($current['key'] ?? null) === $key])>
                            <strong>{{ $persona['title'] }}</strong>
                            <span>{{ $persona['sees'] }}</span>
                            <em>{{ ($current['key'] ?? null) === $key ? 'Signed in' : 'Sign in' }}</em>
                        </button>
                    </li>
                @endforeach
            </ul>
        </form>
        <p class="demo-foot">No password is needed here. A real installation signs people in with their own password and a second step.</p>
    </main>
</div>
</body>
</html>
