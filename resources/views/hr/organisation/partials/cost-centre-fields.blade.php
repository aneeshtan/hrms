{{-- The fields of a cost centre, for the add form ($costCentre null) and each change form. --}}
<div class="fields">
    <div class="field"><label for="cc-code-{{ $key }}">Code</label><input id="cc-code-{{ $key }}" name="code" maxlength="20" value="{{ $costCentre?->code }}" required></div>
    <div class="field"><label for="cc-name-{{ $key }}">Name</label><input id="cc-name-{{ $key }}" name="name" maxlength="120" value="{{ $costCentre?->name }}" required></div>
    <div class="field">
        <label for="cc-company-{{ $key }}">Company</label>
        <select id="cc-company-{{ $key }}" name="company_id">
            @if ($groupHr ?? true)
                <option value="">Whole group</option>
            @endif
            @foreach ($companies as $company)
                <option value="{{ $company->id }}" @selected($costCentre?->company_id === $company->id)>{{ $company->name }}</option>
            @endforeach
        </select>
    </div>
    <div class="field"><label for="cc-gl-{{ $key }}">Ledger code</label><input id="cc-gl-{{ $key }}" name="gl_code" maxlength="30" value="{{ $costCentre?->gl_code }}"></div>
    @if ($costCentre !== null)
        <div class="field">
            <label for="cc-active-{{ $key }}">In use</label>
            <select id="cc-active-{{ $key }}" name="is_active">
                <option value="1" @selected($costCentre->is_active)>Active</option>
                <option value="0" @selected(! $costCentre->is_active)>Not active</option>
            </select>
        </div>
    @endif
</div>
