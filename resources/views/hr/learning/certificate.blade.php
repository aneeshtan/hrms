<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Certificate: {{ $enrolment->course?->title }}</title>
    <style>
        @page { margin: 16mm; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #0d0141; text-align: center; }
        .frame { border: 3px solid #5429ff; padding: 22mm 18mm 16mm; height: 138mm; }
        .org { font-size: 18pt; font-weight: bold; letter-spacing: 3px; }
        .kicker { font-size: 11pt; letter-spacing: 4px; text-transform: uppercase; color: #6b6590; margin-top: 12mm; }
        h1 { font-size: 28pt; margin: 4mm 0 8mm; }
        .name { font-size: 26pt; font-weight: bold; border-bottom: 1px solid #c1c0d1; display: inline-block; padding: 0 14mm 3mm; margin: 4mm 0 8mm; }
        p { font-size: 12pt; line-height: 1.6; margin: 0 0 4mm; }
        .foot { margin-top: 14mm; font-size: 9.5pt; color: #6b6590; }
    </style>
</head>
<body>
    <div class="frame">
        <div class="org">{{ strtoupper($organization) }}</div>
        <div class="kicker">Certificate of completion</div>
        <h1>{{ $enrolment->course?->title }}</h1>
        <p>This certificate is presented to</p>
        <div class="name">{{ $enrolment->user?->name }}</div>
        <p>for completing the course{{ $enrolment->course?->estimated_minutes ? ' (about '.$enrolment->course->estimated_minutes.' minutes)' : '' }}.</p>
        <div class="foot">
            {{ $enrolment->completed_at?->timezone(app(\App\Branding\Branding::class)->timezone())->format('j F Y') }} · Human Resources, {{ $organization }}<br>
            Certificate number {{ $enrolment->certificate_code }} · checked by HR in {{ app(\App\Branding\Branding::class)->productName() }}
        </div>
    </div>
</body>
</html>
