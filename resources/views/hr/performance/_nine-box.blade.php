{{-- The 9-box: potential from high (top) to low, performance from low (left) to high. Expects $box from Calibration::nineBox() (with names) or nineBoxCounts() (counts only). --}}
@php
    $potentialLabels = ['high' => 'High potential', 'medium' => 'Medium potential', 'low' => 'Low potential'];
    $performanceLabels = ['low' => 'Below 3', 'mid' => '3 to 3.9', 'high' => '4 and above'];
@endphp
<div class="scroll">
    <table>
        <thead>
            <tr><th></th>@foreach ($performanceLabels as $label)<th>Performance {{ $label }}</th>@endforeach</tr>
        </thead>
        <tbody>
            @foreach ($potentialLabels as $potential => $label)
                <tr>
                    <th scope="row">{{ $label }}</th>
                    @foreach (array_keys($performanceLabels) as $performance)
                        @php $names = $box['cells'][$potential][$performance]; @endphp
                        <td style="vertical-align:top;min-width:140px">
                            <strong>{{ $box['counts'][$potential][$performance] ?? count($names) }}</strong>
                            @if ($names !== [])
                                <br><span class="meta">{{ implode(', ', $names) }}</span>
                            @endif
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
@if ($box['unplaced'] > 0)
    <p class="meta">{{ $box['unplaced'] }} {{ $box['unplaced'] === 1 ? 'person is' : 'people are' }} not placed yet: they need a rating and a potential.</p>
@endif
