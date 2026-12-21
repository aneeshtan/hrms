{{-- The settings of an extra staff file field, for the add form ($field null) and each change form. --}}
@php use App\Models\HrCustomField; @endphp
<div class="fields">
    <div class="field"><label for="cf-label-{{ $key }}">Label</label><input id="cf-label-{{ $key }}" name="label" maxlength="80" placeholder="Emirates ID" value="{{ $field?->label }}" required></div>
    @if ($field === null)
        <div class="field"><label for="cf-key-{{ $key }}">Key (optional, made from the label)</label><input id="cf-key-{{ $key }}" name="key" maxlength="40" placeholder="emirates_id"></div>
    @endif
    <div class="field">
        <label for="cf-type-{{ $key }}">Kind of value</label>
        <select id="cf-type-{{ $key }}" name="type" required>
            @foreach (HrCustomField::TYPES as $value => $label)
                <option value="{{ $value }}" @selected(($field?->type ?? 'text') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="field"><label for="cf-options-{{ $key }}">Choices, one on each line (for a choice only)</label><textarea id="cf-options-{{ $key }}" name="options" rows="3" maxlength="2000">{{ implode("\n", $field?->options ?? []) }}</textarea></div>
    <div class="field"><label for="cf-country-{{ $key }}">Only in country, two-letter code (blank = all)</label><input id="cf-country-{{ $key }}" name="country" minlength="2" maxlength="2" placeholder="AE" value="{{ $field?->country }}"></div>
    <div class="field">
        <label for="cf-company-{{ $key }}">Only in company</label>
        <select id="cf-company-{{ $key }}" name="company_id">
            <option value="">All companies</option>
            @foreach ($companies as $company)
                <option value="{{ $company->id }}" @selected($field?->company_id === $company->id)>{{ $company->name }}</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label for="cf-sensitive-{{ $key }}">Who sees the value</label>
        <select id="cf-sensitive-{{ $key }}" name="is_sensitive">
            <option value="0" @selected(! $field?->is_sensitive)>HR, the person and their manager</option>
            <option value="1" @selected((bool) $field?->is_sensitive)>Private: HR and the person only</option>
        </select>
    </div>
    <div class="field">
        <label for="cf-required-{{ $key }}">Required</label>
        <select id="cf-required-{{ $key }}" name="is_required">
            <option value="0" @selected(! $field?->is_required)>Optional</option>
            <option value="1" @selected((bool) $field?->is_required)>Required</option>
        </select>
    </div>
    <div class="field"><label for="cf-order-{{ $key }}">Order on the file</label><input id="cf-order-{{ $key }}" name="sort_order" type="number" min="0" max="9999" value="{{ $field?->sort_order ?? 0 }}"></div>
    @if ($field !== null)
        <div class="field">
            <label for="cf-active-{{ $key }}">In use</label>
            <select id="cf-active-{{ $key }}" name="is_active">
                <option value="1" @selected($field->is_active)>Active</option>
                <option value="0" @selected(! $field->is_active)>Not active</option>
            </select>
        </div>
    @endif
</div>
