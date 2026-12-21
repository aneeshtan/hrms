{{-- The details of an asset. Expects $asset (or null), $key and $kinds. --}}
@php $value = fn (string $field) => old($field, $asset?->{$field}); @endphp
<div class="fields">
    <div class="field">
        <label for="asset-{{ $key }}-kind">Kind</label>
        <select id="asset-{{ $key }}-kind" name="kind" required data-no-search>
            @foreach (array_values(array_unique([...$kinds, ...($asset ? [$asset->kind] : [])])) as $kind)
                <option value="{{ $kind }}" @selected($value('kind') === $kind)>{{ $kind }}</option>
            @endforeach
        </select>
    </div>
    <div class="field"><label for="asset-{{ $key }}-tag">Tag or asset number</label><input id="asset-{{ $key }}-tag" name="tag" maxlength="60" required value="{{ $value('tag') }}"></div>
    <div class="field"><label for="asset-{{ $key }}-serial">Serial number</label><input id="asset-{{ $key }}-serial" name="serial" maxlength="80" value="{{ $value('serial') }}"></div>
    <div class="field"><label for="asset-{{ $key }}-description">Description</label><input id="asset-{{ $key }}-description" name="description" maxlength="200" value="{{ $value('description') }}" placeholder="e.g. Dell Latitude 5440"></div>
    <div class="field"><label for="asset-{{ $key }}-value">Value (optional, HR only)</label><input id="asset-{{ $key }}-value" name="value" type="number" min="0" step="0.01" value="{{ $value('value') }}"></div>
    <div class="field"><label for="asset-{{ $key }}-currency">Currency</label><input id="asset-{{ $key }}-currency" name="currency" minlength="3" maxlength="3" value="{{ $value('currency') ?? 'USD' }}"></div>
</div>
