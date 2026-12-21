{{-- The fields of a company or branch, for the add form ($company null) and the change form. HR for part of the group adds branches under what it looks after. --}}
@php
    use App\Models\HrCompany;

    $groupHr ??= true;
    $offersNoParent = $groupHr || ($company !== null && $company->parent_id === null);
@endphp
<div class="fields">
    <div class="field"><label for="co-name-{{ $key }}">Name</label><input id="co-name-{{ $key }}" name="name" maxlength="120" value="{{ $company?->name }}" required></div>
    <div class="field">
        <label for="co-kind-{{ $key }}">Kind</label>
        <select id="co-kind-{{ $key }}" name="kind" required>
            @foreach (HrCompany::KINDS as $value => $label)
                <option value="{{ $value }}" @selected(($company?->kind ?? ($groupHr ? 'company' : 'branch')) === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label for="co-parent-{{ $key }}">Belongs to (needed for a branch)</label>
        <select id="co-parent-{{ $key }}" name="parent_id">
            @if ($offersNoParent)
                <option value="">Nothing</option>
            @endif
            @foreach ($companies as $other)
                @continue($company !== null && $other->id === $company->id)
                <option value="{{ $other->id }}" @selected($company?->parent_id === $other->id)>{{ $other->name }}</option>
            @endforeach
        </select>
    </div>
    <div class="field"><label for="co-country-{{ $key }}">Country, two-letter code</label><input id="co-country-{{ $key }}" name="country" minlength="2" maxlength="2" placeholder="AE" value="{{ $company?->country }}" required></div>
    <div class="field"><label for="co-city-{{ $key }}">City</label><input id="co-city-{{ $key }}" name="city" maxlength="80" value="{{ $company?->city }}"></div>
    <div class="field"><label for="co-currency-{{ $key }}">Currency, three-letter code</label><input id="co-currency-{{ $key }}" name="currency" minlength="3" maxlength="3" value="{{ $company?->currency ?? 'USD' }}" required></div>
    <div class="field">
        <label for="co-week-{{ $key }}">Working week</label>
        <select id="co-week-{{ $key }}" name="work_pattern" required>
            @foreach (HrCompany::WORK_PATTERNS as $value => $label)
                <option value="{{ $value }}" @selected(($company?->work_pattern ?? 'mon_fri') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label for="co-leave-{{ $key }}">Leave is counted in</label>
        <select id="co-leave-{{ $key }}" name="leave_counting" required>
            @foreach (HrCompany::LEAVE_COUNTING as $value => $label)
                <option value="{{ $value }}" @selected(($company?->leave_counting ?? 'working') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label for="co-tz-{{ $key }}">Time zone</label>
        <input id="co-tz-{{ $key }}" name="timezone" maxlength="40" list="co-tz-list-{{ $key }}" placeholder="e.g. Asia/Dubai" value="{{ $company?->timezone }}">
        <datalist id="co-tz-list-{{ $key }}">
            @foreach (timezone_identifiers_list() as $zone)
                <option value="{{ $zone }}"></option>
            @endforeach
        </datalist>
        <p class="hint">Leave empty to use the head office time.</p>
    </div>
    <div class="field"><label for="co-prefix-{{ $key }}">Employee number starts with</label><input id="co-prefix-{{ $key }}" name="employee_no_prefix" maxlength="10" placeholder="e.g. AE" value="{{ $company?->employee_no_prefix }}"></div>
    <div class="field">
        <label for="co-status-{{ $key }}">Status</label>
        <select id="co-status-{{ $key }}" name="status" required>
            @foreach (HrCompany::STATUSES as $value => $label)
                <option value="{{ $value }}" @selected(($company?->status ?? HrCompany::DRAFT) === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    @if ($company !== null)
        <div class="field">
            <label for="co-active-{{ $key }}">In use</label>
            <select id="co-active-{{ $key }}" name="is_active">
                <option value="1" @selected($company->is_active)>Active</option>
                <option value="0" @selected(! $company->is_active)>Not active</option>
            </select>
        </div>
    @endif
</div>
