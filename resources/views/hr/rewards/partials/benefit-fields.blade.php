{{-- The fields of a benefit. Expects $benefit (or null), $grades and $key. --}}
@php use App\Models\HrBenefit; @endphp
<div class="fields">
    <div class="field"><label for="{{ $key }}-name">Name</label><input id="{{ $key }}-name" name="name" maxlength="120" value="{{ $benefit?->name }}" placeholder="Child education allowance" required></div>
    <div class="field"><label for="{{ $key }}-desc">What it covers (optional)</label><input id="{{ $key }}-desc" name="description" maxlength="300" value="{{ $benefit?->description }}"></div>
    <div class="field"><label for="{{ $key }}-country">Country, two-letter code (empty for every country)</label><input id="{{ $key }}-country" name="country" maxlength="2" value="{{ $benefit?->country }}"></div>
    <div class="field">
        <label for="{{ $key }}-from">From grade</label>
        <select id="{{ $key }}-from" name="grade_from_id">
            <option value="">Any</option>
            @foreach ($grades as $grade)<option value="{{ $grade->id }}" @selected($benefit?->grade_from_id === $grade->id)>{{ $grade->code }} {{ $grade->name }}</option>@endforeach
        </select>
    </div>
    <div class="field">
        <label for="{{ $key }}-to">To grade</label>
        <select id="{{ $key }}-to" name="grade_to_id">
            <option value="">Any</option>
            @foreach ($grades as $grade)<option value="{{ $grade->id }}" @selected($benefit?->grade_to_id === $grade->id)>{{ $grade->code }} {{ $grade->name }}</option>@endforeach
        </select>
    </div>
    <div class="field"><label for="{{ $key }}-amount">Amount (empty when it varies)</label><x-hr.money-input id="{{ $key }}-amount" name="amount" :value="$benefit?->amount" :currency="$benefit?->currency ?? 'USD'" currency-from="#{{ $key }}-currency" /></div>
    <div class="field"><label for="{{ $key }}-currency">Currency</label><input id="{{ $key }}-currency" name="currency" minlength="3" maxlength="3" value="{{ $benefit?->currency ?? 'USD' }}" required></div>
    <div class="field">
        <label for="{{ $key }}-freq">How often</label>
        <select id="{{ $key }}-freq" name="frequency">
            @foreach (HrBenefit::FREQUENCIES as $frequency => $label)<option value="{{ $frequency }}" @selected(($benefit?->frequency ?? 'monthly') === $frequency)>{{ $label }}</option>@endforeach
        </select>
    </div>
</div>
<p><label><input type="checkbox" name="is_limit" value="1" @checked($benefit?->is_limit)> The amount is an upper limit, not a fixed figure</label></p>
<p><label><input type="checkbox" name="is_active" value="1" @checked($benefit?->is_active ?? true)> Offered</label></p>
