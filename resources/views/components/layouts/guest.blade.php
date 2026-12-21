@props(['title', 'subtitle' => null])
@php($nonce = \Illuminate\Support\Facades\Vite::cspNonce())
@php($brand = app(\App\Branding\Branding::class))
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title }} · {{ $brand->productName() }}</title>
    <x-favicon />
    <x-app-manifest />
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="{!! $brand->fontStylesheetUrl('400;500;600;700') !!}" rel="stylesheet">
    <style nonce="{{ $nonce }}">
        /* Sign-in and account setup on the design system: a Gradient A cover beside a white form panel. */
        :root {
            --deep-indigo: #0d0141;
            --violet: #5429ff;
            --blue: #0051ff;
            --teal: #00d0ce;
            --page: #eaebf2;
            --lines: #c1c0d1;
            --body: #3f3669;
            --muted: #6b6590;
            --gradient-a: linear-gradient(100deg, #0d0141, #5429ff);
            --gradient-b: linear-gradient(100deg, #0051ff, #00d0ce);
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            min-height: 100vh;
            font-family: '{{ $brand->fontFamily() }}', Arial, Helvetica, sans-serif;
            font-size: 15px;
            line-height: 1.55;
            color: var(--body);
            background: #ffffff;
            -webkit-font-smoothing: antialiased;
        }
        :focus-visible { outline: 2px solid var(--violet); outline-offset: 2px; }
        .guest {
            display: grid;
            min-height: 100vh;
            grid-template-columns: minmax(0, 1fr);
        }
        @media (min-width: 900px) {
            .guest { grid-template-columns: minmax(0, 5fr) minmax(0, 4fr); }
        }

        /* Cover: the white lockup at the darker end of Gradient A, the brand line at the foot. */
        .guest-cover {
            position: relative;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            gap: 32px;
            padding: 24px 20px;
            overflow: hidden;
            background: var(--gradient-a);
            color: #ffffff;
        }
        @media (min-width: 900px) {
            .guest-cover { padding: 56px 64px; }
        }
        .guest-cover::after {
            content: "";
            position: absolute;
            right: -14%;
            bottom: -32%;
            width: 78%;
            aspect-ratio: 3502 / 1633;
            background: {!! $brand->logoMarkUrl() === '' ? 'none' : 'url("'.e($brand->logoMarkUrl()).'")' !!} center / contain no-repeat;
            opacity: .07;
            pointer-events: none;
        }
        .guest-brand { position: relative; z-index: 1; display: flex; flex-direction: column; align-items: flex-start; gap: 10px; }
        .guest-brand img { display: block; width: 168px; height: auto; }
        .guest-brand .rule { display: block; width: 32px; height: 3px; background: var(--gradient-b); }
        .guest-brand .product { font-size: 22px; font-weight: 600; letter-spacing: -0.02em; line-height: 1; }
        .guest-line { position: relative; z-index: 1; display: none; }
        @media (min-width: 900px) {
            .guest-line { display: block; }
        }
        .guest-line strong { display: block; max-width: 12ch; font-size: clamp(36px, 4vw, 52px); font-weight: 600; letter-spacing: -0.03em; line-height: 1.05; }
        .guest-line span { display: block; margin-top: 16px; max-width: 34ch; color: var(--page); font-size: 16px; }

        /* Form panel */
        .guest-panel { display: flex; align-items: center; justify-content: center; padding: 40px 20px 56px; background: #ffffff; }
        .guest-form { width: 100%; max-width: 380px; }
        .guest-form h1 { color: var(--deep-indigo); font-size: 32px; font-weight: 600; letter-spacing: -0.03em; line-height: 1.15; }
        .guest-form h1::after { content: ""; display: block; width: 56px; height: 3px; margin: 14px 0 28px; background: var(--gradient-b); }
        .hrc-login-subtitle { margin: -14px 0 24px; color: var(--body); font-size: 15px; }
        .hrc-form-group { margin-bottom: 20px; }
        .hrc-label, label { display: block; margin-bottom: 6px; color: var(--deep-indigo); font-size: 14px; font-weight: 600; }
        .hrc-input, input[type="text"], input[type="email"], input[type="password"] {
            width: 100%;
            min-height: 46px;
            padding: 10px 14px;
            border: 1px solid var(--lines);
            border-radius: 0;
            background: #ffffff;
            color: var(--deep-indigo);
            font: inherit;
        }
        .hrc-input::placeholder, input::placeholder { color: var(--muted); }
        .hrc-input:focus, input:focus { border-color: var(--violet); outline: 2px solid var(--violet); outline-offset: 0; }
        .hrc-btn-submit, button[type="submit"] {
            width: 100%;
            min-height: 48px;
            margin-top: 8px;
            padding: 0 24px;
            border: 1.5px solid var(--violet);
            border-radius: 0;
            background: var(--violet);
            color: #ffffff;
            font: inherit;
            font-size: 14px;
            font-weight: 600;
            letter-spacing: .08em;
            text-transform: uppercase;
            cursor: pointer;
            transition: background-color 150ms, border-color 150ms;
        }
        .hrc-btn-submit:hover, button[type="submit"]:hover { background: var(--blue); border-color: var(--blue); }
        .hrc-alert-error, .error { margin-top: 6px; padding: 8px 12px; border: 1px solid #fecaca; background: #fef2f2; color: #b91c1c; font-size: 13px; }
        .notice { margin-bottom: 20px; padding: 10px 14px; border: 1px solid #d6ccff; background: #f1edff; color: #3410b8; font-size: 14px; }
        .hint { margin-top: 22px; color: var(--body); font-size: 14px; line-height: 1.5; }
        .steps { margin: 0 0 18px; padding-left: 20px; color: var(--body); font-size: 14px; }
        .steps li { margin-bottom: 6px; }
        .qr { display: block; width: 192px; height: 192px; margin: 16px auto; padding: 8px; border: 1px solid var(--lines); background: #ffffff; }
        code, .codes { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
        .secret { padding: 3px 6px; background: var(--page); font-size: 13px; word-break: break-all; }
        .codes { columns: 2; margin: 12px 0; padding: 12px 16px; border: 1px solid var(--lines); background: #f6f6fa; font-size: 13px; list-style: none; }
        details { margin-top: 18px; }
        summary { color: var(--violet); font-size: 14px; font-weight: 600; cursor: pointer; }
        a { color: var(--blue); }
        @media (prefers-reduced-motion: reduce) {
            * { transition: none !important; }
        }
        /* Touch screens: fields at 16px so iOS does not zoom on focus; the page clears the notch (viewport-fit=cover). */
        html { -webkit-text-size-adjust: 100%; text-size-adjust: 100%; }
        @media (pointer: coarse) {
            input:not([type="checkbox"]):not([type="radio"]), select, textarea { font-size: 16px; }
            /* The recovery-code toggle and a label around a checkbox are 44px targets. */
            summary { display: flex; align-items: center; min-height: 44px; }
            label:has(input[type="checkbox"]) { display: flex; align-items: center; gap: 8px; min-height: 44px; }
        }
        .guest-cover {
            padding-top: max(24px, env(safe-area-inset-top, 0px));
            padding-left: max(20px, env(safe-area-inset-left, 0px));
            padding-right: max(20px, env(safe-area-inset-right, 0px));
        }
        .guest-panel {
            padding-left: max(20px, env(safe-area-inset-left, 0px));
            padding-right: max(20px, env(safe-area-inset-right, 0px));
            padding-bottom: max(56px, calc(24px + env(safe-area-inset-bottom, 0px)));
        }
        @media (min-width: 900px) {
            .guest-cover { padding: 56px 64px; }
            .guest-panel { padding: 40px 20px 56px; }
        }

        /* Sent: the button says what is happening over a running Gradient B line and takes no second tap. On phones
           and in the installed app the navy launch screen follows at once, so signing in reads as one step. */
        button[type="submit"][aria-busy="true"] { position: relative; overflow: hidden; pointer-events: none; }
        button[type="submit"][aria-busy="true"]::after,
        .guest-launch-track > span {
            content: "";
            position: absolute;
            left: 0;
            bottom: 0;
            width: 40%;
            height: 3px;
            background: var(--gradient-b);
            animation: guest-running 1.1s ease-in-out infinite;
        }
        .guest-launch { display: none; }
        html.guest-launching .guest-launch {
            position: fixed;
            inset: 0;
            z-index: 10;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 28px;
            background: var(--deep-indigo);
            animation: guest-launch-in 160ms ease-out both;
        }
        .guest-launch img { width: 168px; height: auto; }
        .guest-launch-track { position: relative; width: 120px; height: 2px; overflow: hidden; background: rgba(255, 255, 255, .16); }
        .guest-launch-track > span { height: 100%; }
        @keyframes guest-running { from { transform: translateX(-100%); } to { transform: translateX(260%); } }
        @keyframes guest-launch-in { from { opacity: 0; } to { opacity: 1; } }
        @media (prefers-reduced-motion: reduce) {
            button[type="submit"][aria-busy="true"]::after, .guest-launch-track > span { animation: none; width: 100%; }
            html.guest-launching .guest-launch { animation: none; }
        }
    </style>
    {{-- The brand's colours over the values above (App\Branding\Branding); with the default brand they are the same. --}}
    @php($brandColours = $brand->colours())
    <style nonce="{{ $nonce }}">:root{--deep-indigo:{{ $brandColours['sidebar'] ?? '#0d0141' }};--violet:{{ $brandColours['primary'] ?? '#5429ff' }};--blue:{{ $brandColours['secondary'] ?? '#0051ff' }};--teal:{{ $brandColours['accent'] ?? '#00d0ce' }};--gradient-a:linear-gradient(100deg,{{ $brandColours['sidebar'] ?? '#0d0141' }},{{ $brandColours['primary'] ?? '#5429ff' }});--gradient-b:linear-gradient(100deg,{{ $brandColours['secondary'] ?? '#0051ff' }},{{ $brandColours['accent'] ?? '#00d0ce' }})}</style>
</head>
<body>
    <div class="guest">
        <aside class="guest-cover">
            <div class="guest-brand" aria-label="{{ $brand->productName() }}">
                @if ($brand->logoLockupUrl() !== '')
                <img src="{{ $brand->logoLockupUrl() }}" alt="" width="168" height="21">
                @else
                <span class="product">{{ $brand->shortName() }}</span>
                @endif
                <span class="rule" aria-hidden="true"></span>
                <span class="product" aria-hidden="true">{{ $brand->productWord() }}</span>
            </div>
            <p class="guest-line"><strong>{{ $brand->tagline() }}</strong><span>{{ $brand->taglineDetail() }}</span></p>
        </aside>
        <main class="guest-panel">
            <div class="guest-form">
                <h1 class="hrc-login-title">{{ $title }}</h1>

                @if (!empty($subtitle))
                    <p class="hrc-login-subtitle">{{ $subtitle }}</p>
                @endif

                @if (session('status'))
                    <div class="notice" role="status">{{ session('status') }}</div>
                @endif

                {{ $slot }}
            </div>
        </main>
    </div>
    @if ($brand->logoLockupUrl() !== '')
    <div class="guest-launch" aria-hidden="true">
        <img src="{{ $brand->logoLockupUrl() }}" alt="" width="168" height="21">
        <span class="guest-launch-track"><span></span></span>
    </div>
    @endif
    <script nonce="{{ $nonce }}">
    (function () {
        'use strict';
        let sent = false;
        document.addEventListener('submit', function (event) {
            const form = event.target;
            if (sent) { event.preventDefault(); return; }
            if (event.defaultPrevented) return;
            sent = true;
            const button = form.querySelector('button[type="submit"]');
            if (button) {
                button.setAttribute('aria-busy', 'true');
                if (button.dataset.busyLabel) { button.dataset.label = button.textContent; button.textContent = button.dataset.busyLabel; }
            }
            try { sessionStorage.removeItem('portal.launched'); } catch (_) {}
            if (form.querySelector('input[type="password"], input[name="code"], input[name="recovery_code"]') && matchMedia('(max-width: 900px), (display-mode: standalone)').matches) {
                setTimeout(function () { document.documentElement.classList.add('guest-launching'); }, 120);
            }
        });
        // Back to this page from the browser's history: ready to send again.
        window.addEventListener('pageshow', function (event) {
            if (!event.persisted) return;
            sent = false;
            document.documentElement.classList.remove('guest-launching');
            document.querySelectorAll('button[aria-busy="true"]').forEach(function (button) {
                button.removeAttribute('aria-busy');
                if (button.dataset.label) button.textContent = button.dataset.label;
            });
        });
    }());
    </script>
</body>
</html>
