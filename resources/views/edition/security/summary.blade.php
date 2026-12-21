{{-- The controls summary (SecurityController::summary and downloadSummary): one page an operator hands to a client's
     security reviewer, listing the controls of THIS install with their values and the date. Standalone, so it prints
     cleanly and the downloaded copy opens on its own; the downloaded copy loads no script. It claims no certification. --}}
@php
    $nonce = \Illuminate\Support\Facades\Vite::cspNonce();
    $date = $generatedAt->timezone(config('app.timezone'));
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Security controls summary: {{ $brand->productName() }}, {{ $date->format('j F Y') }}</title>
    <style @unless ($download) nonce="{{ $nonce }}" @endunless>
        body { font-family: system-ui, -apple-system, 'Segoe UI', sans-serif; color: #1b2421; margin: 0; padding: 32px; line-height: 1.45; font-size: 14px; }
        main { max-width: 900px; margin: 0 auto; }
        h1 { font-size: 22px; margin: 0 0 4px; }
        h2 { font-size: 16px; margin: 28px 0 8px; border-bottom: 1px solid #d5dbd8; padding-bottom: 4px; }
        p { margin: 0 0 8px; }
        .meta { color: #55625d; }
        table { width: 100%; border-collapse: collapse; }
        th, td { text-align: left; vertical-align: top; padding: 6px 8px; border-bottom: 1px solid #eceff0; }
        th { width: 30%; font-weight: 600; }
        code { font-size: 12px; }
        .actions { margin: 0 0 20px; }
        .actions button, .actions a { font: inherit; margin-right: 12px; }
        footer { margin-top: 32px; color: #55625d; font-size: 12px; }
        @media print { body { padding: 0; } .actions { display: none; } h2 { break-after: avoid; } tr { break-inside: avoid; } }
    </style>
    @unless ($download)
        <script defer src="{{ asset('assets/js/hr-security-summary.js') }}?v={{ @filemtime(public_path('assets/js/hr-security-summary.js')) }}"></script>
    @endunless
</head>
<body>
<main>
    @unless ($download)
        <p class="actions"><button type="button" data-security-print>Print</button><a href="{{ route('hr.security.summary.download') }}">Download</a><a href="{{ route('hr.security.index') }}">Back</a></p>
    @endunless

    <h1>Security controls summary</h1>
    <p>{{ $brand->productName() }}, the HR system of {{ $brand->organisationName() }}</p>
    <p class="meta">Read from the running configuration of {{ config('app.url') }} on {{ $date->format('j F Y, H:i T') }}.</p>
    <p class="meta">This summary describes the controls this installation has in place. It is not a certification or an audit report.</p>

    <h2>Signing in</h2>
    <table>
        @foreach ($signIn as $control)
            <tr><th scope="row">{{ $control['label'] }}</th><td>{{ $control['value'] }}</td></tr>
        @endforeach
    </table>

    <h2>Encrypted at rest</h2>
    <table>
        @foreach ($encryption['controls'] as $control)
            <tr><th scope="row">{{ $control['label'] }}</th><td>{{ $control['value'] }}</td></tr>
        @endforeach
        <tr>
            <th scope="row">Encrypted columns</th>
            <td>
                @foreach ($encryption['columns'] as $table => $columns)
                    <code>{{ $table }}</code>: {{ implode(', ', $columns) }}@if (! $loop->last)<br>@endif
                @endforeach
            </td>
        </tr>
    </table>

    <h2>Where the data lives</h2>
    <table>
        @foreach ($hosting as $control)
            <tr><th scope="row">{{ $control['label'] }}</th><td>{{ $control['value'] }}</td></tr>
        @endforeach
    </table>

    <h2>Who has the widest access</h2>
    <table>
        <tr><th scope="row">Administrators</th><td>{{ $accessCounts['administrators'] }} active</td></tr>
        <tr><th scope="row">HR for the whole group</th><td>{{ $accessCounts['group_hr'] }}</td></tr>
        <tr><th scope="row">HR for part of the group</th><td>{{ $accessCounts['other_hr'] }}</td></tr>
        <tr><th scope="row">Managers who read only</th><td>{{ $accessCounts['viewers'] }}</td></tr>
        <tr><th scope="row">Access control</th><td>Each HR person's access is limited to the countries or companies granted to them. Pay is shown only where their access says so.</td></tr>
    </table>

    <h2>Audit trail</h2>
    <table>
        @foreach ($auditing as $control)
            <tr><th scope="row">{{ $control['label'] }}</th><td>{{ $control['value'] }}</td></tr>
        @endforeach
    </table>

    <footer>Prepared for {{ $brand->organisationName() }} on {{ $date->format('j F Y') }}. Values change when the installation's settings change; ask for a fresh copy after any change.</footer>
</main>
</body>
</html>
