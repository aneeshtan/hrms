<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Expense claim form</title>
    <style>
        @page { margin: 20mm 18mm 20mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5pt; line-height: 1.45; color: #0d0141; }
        .head { border-bottom: 2px solid #5429ff; padding-bottom: 8px; margin-bottom: 16px; }
        .org { font-size: 18pt; font-weight: bold; letter-spacing: 2px; }
        .small { font-size: 8pt; color: #6b6590; }
        h1 { font-size: 13pt; margin: 12px 0 6px; }
        h2 { font-size: 10.5pt; margin: 14px 0 4px; }
        table { width: 100%; border-collapse: collapse; margin: 6px 0 10px; }
        th, td { text-align: left; padding: 6px; border: 1px solid #c1c0d1; vertical-align: top; }
        .blank td { height: 18px; }
        .facts td { border: 0; border-bottom: 1px solid #c1c0d1; height: 18px; }
        .facts td.label { width: 32%; border: 0; }
        .sign td { border: 0; width: 33%; padding-top: 28px; }
    </style>
</head>
<body>
    <div class="head">
        <div class="org">{{ strtoupper(app(\App\Branding\Branding::class)->organisationName()) }}</div>
        <div class="small">{{ $address }}</div>
    </div>

    <h1>Expense claim form</h1>
    <p class="small">Use this form only when the Travel &amp; expenses page cannot be used. Attach every receipt. Hand it in within {{ $dueDays }} days of the end of the trip, or of the expense; a later claim needs a reason. Any cash advance is taken off the total.</p>

    <table class="facts">
        <tr><td class="label">Name</td><td></td></tr>
        <tr><td class="label">Employee number</td><td></td></tr>
        <tr><td class="label">Trip (destination and dates), or what the claim is for</td><td></td></tr>
        <tr><td class="label">Cash advance received</td><td></td></tr>
        <tr><td class="label">Reason, if handed in late</td><td></td></tr>
    </table>

    <h2>Expenses</h2>
    <p class="small">Categories: {{ implode(', ', $categories) }}.</p>
    <table>
        <thead><tr><th style="width:14%">Date</th><th style="width:18%">Category</th><th>Description</th><th style="width:10%">Currency</th><th style="width:14%">Amount</th><th style="width:10%">Receipt</th></tr></thead>
        <tbody class="blank">
            @for ($row = 0; $row < 12; $row++)
                <tr><td></td><td></td><td></td><td></td><td></td><td></td></tr>
            @endfor
            <tr><td colspan="4"><strong>Total</strong></td><td></td><td></td></tr>
        </tbody>
    </table>

    <h2>Trip report (for a trip)</h2>
    <table class="blank"><tr><td style="height:70px"></td></tr></table>

    <table class="sign">
        <tr>
            <td>Employee<br><br>______________________<br>Date</td>
            <td>Manager<br><br>______________________<br>Date</td>
            <td>HR / Finance<br><br>______________________<br>Rate and payment</td>
        </tr>
    </table>
</body>
</html>
