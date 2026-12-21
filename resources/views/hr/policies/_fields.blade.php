{{-- The fields HR fills in for a policy: used to add one ($policy null) and to change or replace one. --}}
@php
    $p = $policy ?? null;
    $key = $p?->id ?? 'new';
    $value = fn (string $field, mixed $default = null) => $p === null ? old($field, $default) : ($p->{$field} ?? $default);
@endphp
<div class="fields">
    <div class="field"><label for="pol-title-{{ $key }}">Title</label><input id="pol-title-{{ $key }}" name="title" maxlength="160" required value="{{ $value('title') }}"></div>
    <div class="field">
        <label for="pol-category-{{ $key }}">Type</label>
        <select id="pol-category-{{ $key }}" name="category" required>
            @foreach (\App\Models\HrPolicy::CATEGORIES as $category => $label)
                <option value="{{ $category }}" @selected($value('category', 'policy') === $category)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="field" style="flex:2"><label for="pol-summary-{{ $key }}">Short summary</label><input id="pol-summary-{{ $key }}" name="summary" maxlength="500" value="{{ $value('summary') }}"></div>
</div>
<div class="fields">
    <div class="field"><label for="pol-pdf-{{ $key }}">{{ $p === null ? 'Final PDF (up to 15 MB)' : 'New version: final PDF (up to 15 MB)' }}</label><input id="pol-pdf-{{ $key }}" name="pdf" type="file" accept=".pdf,application/pdf" @required($p === null)></div>
    <div class="field"><label for="pol-version-{{ $key }}">Version</label><input id="pol-version-{{ $key }}" name="version_label" maxlength="40" placeholder="e.g. 2.0" @required($p === null) value="{{ $p === null ? old('version_label') : '' }}"></div>
    <div class="field"><label for="pol-effective-{{ $key }}">In force from</label><input id="pol-effective-{{ $key }}" name="effective_on" type="date" @required($p === null) value="{{ $p === null ? old('effective_on') : '' }}"></div>
</div>
@if ($p !== null)
    <p class="meta">Leave the PDF, version and date empty to change only the details. A new PDF keeps the old version as history.</p>
@endif
<div class="fields">
    <div class="field">
        <label for="pol-department-{{ $key }}">Department</label>
        <select id="pol-department-{{ $key }}" name="department_id">
            <option value="">Every department</option>
            @foreach ($departments as $department)
                <option value="{{ $department->id }}" @selected((int) $value('department_id') === $department->id)>{{ $department->name }}</option>
            @endforeach
        </select>
    </div>
    @if ($choices['countries'] !== [])
        <div class="field">
            <label for="pol-country-{{ $key }}">Country</label>
            <select id="pol-country-{{ $key }}" name="country_code">
                <option value="">Every country</option>
                @foreach ($choices['countries'] as $country)
                    <option value="{{ $country }}" @selected($value('country_code') === $country)>{{ $country }}</option>
                @endforeach
            </select>
        </div>
    @endif
    @if ($choices['companies'] !== [])
        <div class="field">
            <label for="pol-company-{{ $key }}">Company</label>
            <select id="pol-company-{{ $key }}" name="company_id">
                <option value="">Every company</option>
                @foreach ($choices['companies'] as $id => $name)
                    <option value="{{ $id }}" @selected((int) $value('company_id') === $id)>{{ $name }}</option>
                @endforeach
            </select>
        </div>
    @endif
</div>
@include('hr.partials.grade-limit', ['limited' => $p, 'grades' => $choices['grades']])
<p class="meta">The policy is for everyone unless you choose a limit. With more than one limit, a person must match all of them.</p>
<p>
    <label><input type="checkbox" name="requires_signature" value="1" @checked($value('requires_signature', true))> Everyone it is for must sign it</label><br>
    <label><input type="checkbox" name="resign_yearly" value="1" @checked($value('resign_yearly'))> Signed again every 12 months</label><br>
    <label><input type="checkbox" name="important" value="1" @checked($value('important'))> Important: people who have not signed are reminded every 7 days</label>
</p>
