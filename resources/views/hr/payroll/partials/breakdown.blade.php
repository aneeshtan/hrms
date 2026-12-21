{{-- One person's pay from gross to net. Expects $result (GrossToNet::calculate) and $line. --}}
@php
    $money = fn (string $value): string => number_format((float) $value, 2);
@endphp
<div class="scroll">
    <table>
        <thead><tr><th>Earnings</th><th>{{ $result['currency'] }}</th><th>Deductions</th><th>{{ $result['currency'] }}</th><th>Employer costs</th><th>{{ $result['currency'] }}</th></tr></thead>
        <tbody>
            @for ($row = 0; $row < max(count($result['earnings']), count($result['deductions']), count($result['employer']), 1); $row++)
                <tr>
                    <td>{{ $result['earnings'][$row]['label'] ?? '' }}</td><td>{{ isset($result['earnings'][$row]) ? $money($result['earnings'][$row]['amount']) : '' }}</td>
                    <td>{{ $result['deductions'][$row]['label'] ?? '' }}</td><td>{{ isset($result['deductions'][$row]) ? $money($result['deductions'][$row]['amount']) : '' }}</td>
                    <td>{{ $result['employer'][$row]['label'] ?? '' }}</td><td>{{ isset($result['employer'][$row]) ? $money($result['employer'][$row]['amount']) : '' }}</td>
                </tr>
            @endfor
        </tbody>
        <tfoot>
            <tr><td>Total earnings</td><td>{{ $money($result['gross']) }}</td><td>Total deductions</td><td>{{ $money($result['total_deductions']) }}</td><td>Employer cost</td><td>{{ $money($result['employer_cost']) }}</td></tr>
        </tfoot>
    </table>
</div>
<p><strong>Net pay {{ $result['currency'] }} {{ $money($result['net']) }}</strong> (WPS fixed {{ $money($result['wps_fixed']) }}, variable {{ $money($result['wps_variable']) }})</p>
@foreach ($result['flags'] as $flag)
    <p><span class="pill pill-amber">Note</span> {{ $flag }}</p>
@endforeach
