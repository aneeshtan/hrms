@php
    $person = $settlement->user;
    $number = fn (float|int|string|null $value): string => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Final settlement statement {{ $settlement->reference }}</title>
    <style>
        {!! \App\Documents\Letterhead::styles() !!}
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10pt; line-height: 1.5; color: #0d0141; }
        .small { font-size: 8.5pt; color: #6b6590; }
        h1 { font-size: 14pt; margin: 18px 0 6px; }
        table { width: 100%; border-collapse: collapse; margin: 10px 0 16px; }
        th, td { text-align: left; padding: 5px 6px; border-bottom: 1px solid #c1c0d1; vertical-align: top; }
        td.amount, th.amount { text-align: right; white-space: nowrap; }
        .facts td { border: 0; padding: 2px 6px 2px 0; }
        .estimate { border: 1px solid #5429ff; padding: 8px 10px; margin: 12px 0; }
        .total td { font-weight: bold; border-top: 2px solid #0d0141; }
        .sign { margin-top: 34px; }
        .sign td { border: 0; width: 50%; padding-top: 30px; }
        .foot { position: fixed; bottom: -10mm; left: 0; right: 0; font-size: 7.5pt; line-height: 1.4; }
    </style>
</head>
<body>
    {!! \App\Documents\Letterhead::marks() !!}

    <h1>Final settlement statement</h1>
    <div class="small">Reference {{ $settlement->reference }} · {{ $settlement->finalised_at?->timezone(app(\App\Branding\Branding::class)->timezone())->format('j F Y') }}</div>

    <div class="estimate"><strong>Estimate.</strong> {{ \App\Hr\Exits\Settlements::ESTIMATE }}</div>

    <table class="facts">
        <tr><td>Employee</td><td>{{ $person?->name }}@if ($person?->employeeProfile?->employee_no) ({{ $person->employeeProfile->employee_no }})@endif</td></tr>
        <tr><td>Reason for leaving</td><td>{{ $separation?->kindLabel() }}</td></tr>
        <tr><td>Service</td><td>{{ $settlement->joined_on->format('j F Y') }} to {{ $settlement->left_on->format('j F Y') }} ({{ $number($settlement->service_years) }} years)</td></tr>
        <tr><td>Monthly pay</td><td>Basic {{ $settlement->currency }} {{ number_format((float) $settlement->basic, 2) }} · gross {{ $settlement->currency }} {{ number_format((float) $settlement->gross, 2) }}</td></tr>
    </table>

    <table>
        <thead><tr><th>Line</th><th>Working</th><th class="amount">Estimated amount ({{ $settlement->currency }})</th></tr></thead>
        <tbody>
            @foreach ($lines as $line)
                <tr><td>{{ $line['label'] }}</td><td>{{ $line['working'] }}</td><td class="amount">{{ number_format((float) $line['amount'], 2) }}</td></tr>
            @endforeach
            <tr><td colspan="2">Earnings</td><td class="amount">{{ number_format((float) $settlement->total_earnings, 2) }}</td></tr>
            <tr><td colspan="2">Deductions</td><td class="amount">{{ number_format((float) $settlement->total_deductions, 2) }}</td></tr>
            <tr class="total"><td colspan="2">Estimated net settlement</td><td class="amount">{{ $settlement->currency }} {{ number_format((float) $settlement->net, 2) }}</td></tr>
        </tbody>
    </table>

    <table class="sign">
        <tr>
            <td>Prepared by<br><strong>{{ $settlement->preparer?->name ?? 'Human Resources' }}</strong></td>
            <td>Finalised by<br><strong>{{ $settlement->finaliser?->name ?? 'Human Resources' }}</strong></td>
        </tr>
        <tr>
            <td>Received by the employee<br><br>______________________</td>
            <td>Date<br><br>______________________</td>
        </tr>
    </table>

    <div class="foot small">Reference {{ $settlement->reference }}. {{ \App\Hr\Exits\Settlements::ESTIMATE }}</div>
</body>
</html>
