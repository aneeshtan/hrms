{{-- The rules of a compensation review. Expects $rules: name, effective_on, basis, inflation_pct, inflation_by_country,
     merit_matrix, promotion_pct, budget_pct, manager_points; and $key to keep field ids apart. --}}
@php
    use App\Hr\Rewards\MeritMatrix;
    use App\Models\HrCompReview;

    $byCountry = collect($rules['inflation_by_country'] ?? [])->map(fn ($pct, $country) => ['country' => $country, 'pct' => $pct])->values()->all();
    $byCountry = array_pad($byCountry, count($byCountry) + 2, ['country' => '', 'pct' => '']);
@endphp
<div class="fields">
    <div class="field"><label for="{{ $key }}-name">Name</label><input id="{{ $key }}-name" name="name" maxlength="120" value="{{ old('name', $rules['name']) }}" required></div>
    <div class="field"><label for="{{ $key }}-effective">New pay from</label><input id="{{ $key }}-effective" name="effective_on" type="date" value="{{ old('effective_on', $rules['effective_on']) }}" required></div>
    <div class="field">
        <label for="{{ $key }}-basis">Increase applied to</label>
        <select id="{{ $key }}-basis" name="basis">
            @foreach (HrCompReview::BASES as $basis => $label)
                <option value="{{ $basis }}" @selected(old('basis', $rules['basis']) === $basis)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="field"><label for="{{ $key }}-inflation">Inflation for everyone, %</label><input id="{{ $key }}-inflation" name="inflation_pct" type="number" step="0.01" min="0" max="50" value="{{ old('inflation_pct', $rules['inflation_pct']) }}" required></div>
    <div class="field"><label for="{{ $key }}-promotion">Promotion increase, %</label><input id="{{ $key }}-promotion" name="promotion_pct" type="number" step="0.01" min="0" max="50" value="{{ old('promotion_pct', $rules['promotion_pct']) }}" required></div>
    <div class="field"><label for="{{ $key }}-budget">Budget pool, % of monthly payroll</label><input id="{{ $key }}-budget" name="budget_pct" type="number" step="0.01" min="0" max="50" value="{{ old('budget_pct', $rules['budget_pct']) }}" required></div>
    <div class="field"><label for="{{ $key }}-points">Managers may adjust by up to, points</label><input id="{{ $key }}-points" name="manager_points" type="number" step="0.01" min="0" max="10" value="{{ old('manager_points', $rules['manager_points']) }}" required></div>
</div>

<h3>Inflation by country</h3>
<p class="meta">Only where it differs from the figure for everyone. Two-letter country code of the company a person is employed by.</p>
<div class="fields">
    @foreach ($byCountry as $index => $row)
        <div class="field"><label for="{{ $key }}-country-{{ $index }}">Country</label><input id="{{ $key }}-country-{{ $index }}" name="inflation_by_country[{{ $index }}][country]" maxlength="2" value="{{ $row['country'] }}"></div>
        <div class="field"><label for="{{ $key }}-country-pct-{{ $index }}">Inflation, %</label><input id="{{ $key }}-country-pct-{{ $index }}" name="inflation_by_country[{{ $index }}][pct]" type="number" step="0.01" min="0" max="50" value="{{ $row['pct'] }}"></div>
    @endforeach
</div>

<h3>Merit matrix, % by rating and compa-ratio</h3>
<p class="meta">Compa-ratio is gross pay divided by the midpoint of the grade's range. Someone with no approved range counts in the middle column; someone with no rating gets no merit increase.</p>
<div class="scroll">
    <table>
        <thead><tr><th>Rating</th>@foreach (MeritMatrix::COMPA_BANDS as $label)<th>{{ $label }}</th>@endforeach</tr></thead>
        <tbody>
            @foreach (MeritMatrix::RATING_BANDS as $band => $row)
                <tr>
                    <th scope="row">{{ $row['label'] }}</th>
                    @foreach (array_keys(MeritMatrix::COMPA_BANDS) as $column)
                        <td><input aria-label="Merit for rating {{ $row['label'] }}, {{ MeritMatrix::COMPA_BANDS[$column] }}" name="matrix[{{ $band }}][{{ $column }}]" type="number" step="0.01" min="0" max="50" value="{{ old('matrix.'.$band.'.'.$column, $rules['merit_matrix'][$band][$column] ?? MeritMatrix::DEFAULT[$band][$column]) }}" style="max-width:7em"></td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
