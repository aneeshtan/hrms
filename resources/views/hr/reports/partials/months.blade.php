{{--
    Joiners and leavers by month as paired columns, drawn on the server as SVG. $monthly: Workforce::monthly() rows.
--}}
@php
    $peak = max(1, ...array_map(fn ($month) => max($month['joiners'], $month['leavers']), $monthly));
    $first = $monthly[0]['label'] ?? '';
    $last = $monthly[count($monthly) - 1]['label'] ?? '';
@endphp
<svg class="hr-chart" viewBox="0 0 720 200" role="img" aria-label="People who joined and left each month, {{ $first }} to {{ $last }}">
    <title>People who joined and left each month, {{ $first }} to {{ $last }}</title>
    <line class="hr-chart-rule" x1="0" y1="150.5" x2="720" y2="150.5"/>
    @foreach ($monthly as $index => $month)
        @php
            $joined = round($month['joiners'] / $peak * 120, 1);
            $left = round($month['leavers'] / $peak * 120, 1);
            $x = $index * 60 + 8;
        @endphp
        <rect class="hr-chart-bar" x="{{ $x }}" y="{{ 150 - $joined }}" width="21" height="{{ $joined }}"/>
        <rect class="hr-chart-bar-alt" x="{{ $x + 23 }}" y="{{ 150 - $left }}" width="21" height="{{ $left }}"/>
        <text class="hr-chart-value" x="{{ $x + 10 }}" y="{{ 145 - $joined }}" text-anchor="middle">{{ $month['joiners'] }}</text>
        <text class="hr-chart-value" x="{{ $x + 34 }}" y="{{ 145 - $left }}" text-anchor="middle">{{ $month['leavers'] }}</text>
        <text class="hr-chart-axis" x="{{ $x + 22 }}" y="168" text-anchor="middle">{{ substr($month['label'], 0, 3) }}</text>
        <text class="hr-chart-axis" x="{{ $x + 22 }}" y="182" text-anchor="middle">{{ substr($month['label'], -4) }}</text>
    @endforeach
</svg>
<ul class="hr-chart-legend">
    <li><span class="hr-chart-key" aria-hidden="true"></span>Joined</li>
    <li><span class="hr-chart-key hr-chart-key-alt" aria-hidden="true"></span>Left</li>
</ul>
