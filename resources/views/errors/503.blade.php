{{-- Shown while the site is in maintenance (artisan down --render). Self-contained: no assets, routes or database. --}}
@verbatim
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<meta http-equiv="refresh" content="30">
<title>Back in a moment</title>
<style>
    :root { color-scheme: light; --ink: #111827; --muted: #4b5563; --accent: #4f46e5; --paper: #f9fafb; }
    * { box-sizing: border-box; }
    html, body { margin: 0; height: 100%; }
    body { font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: var(--ink); background: var(--paper); }
    main { height: 100%; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 8px; padding: 16px; text-align: center; }
    h1 { margin: 0; font-size: clamp(24px, 4vw, 32px); letter-spacing: -.02em; }
    p { margin: 0; max-width: 480px; color: var(--muted); line-height: 1.55; }
    .bar { margin-top: 16px; width: min(320px, 100%); height: 4px; background: #e5e7eb; overflow: hidden; }
    .bar span { display: block; width: 40%; height: 100%; background: var(--accent); animation: slide 1.6s ease-in-out infinite; }
    @keyframes slide { from { transform: translateX(-100%); } to { transform: translateX(250%); } }
    @media (prefers-reduced-motion: reduce) { .bar span { animation: none; } }
</style>
</head>
<body>
<main>
    <h1>Back in a moment</h1>
    <p>The system is being updated. This page refreshes on its own; nothing you saved is lost.</p>
    <div class="bar" aria-hidden="true"><span></span></div>
</main>
</body>
</html>
@endverbatim
