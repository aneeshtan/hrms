{{--
    A horizontal bar chart drawn on the server as SVG. $bars: list of ['label' => string, 'value' => number];
    $title: what the chart shows, read out by screen readers. Bars are sized by attributes, never inline styles.
--}}
@php
    $rowHeight = 26;
    $labelWidth = 220;
    $barWidth = 380;
    $peak = max(1, ...array_map(fn ($bar) => (float) $bar['value'], $bars ?: [['value' => 1]]));
    $height = max(1, count($bars)) * $rowHeight + 4;
    $format = fn ($value) => is_float($value) && floor($value) != $value ? number_format($value, 1) : number_format((float) $value);
@endphp
@if ($bars === [])
    <p class="muted">{{ $empty ?? 'Nothing to show yet.' }}</p>
@else
    <svg class="hr-chart" viewBox="0 0 680 {{ $height }}" role="img" aria-label="{{ $title }}">
        <title>{{ $title }}</title>
        @foreach ($bars as $index => $bar)
            @php
                $y = $index * $rowHeight + 2;
                $width = round((float) $bar['value'] / $peak * $barWidth, 1);
                $label = mb_strlen($bar['label']) > 32 ? mb_substr($bar['label'], 0, 31).'…' : $bar['label'];
            @endphp
            <text class="hr-chart-label" x="0" y="{{ $y + 16 }}">{{ $label }}</text>
            <rect class="hr-chart-bar" x="{{ $labelWidth }}" y="{{ $y + 3 }}" width="{{ max(1, $width) }}" height="{{ $rowHeight - 8 }}"/>
            <text class="hr-chart-value" x="{{ $labelWidth + max(1, $width) + 6 }}" y="{{ $y + 16 }}">{{ $format($bar['value']) }}</text>
        @endforeach
    </svg>
@endif
