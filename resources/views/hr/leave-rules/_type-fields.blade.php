{{-- The fields of one kind of leave. $type is the row being changed, or null for a new one; $key keeps the ids apart.
     $start is the default kind a new row starts from, or null. --}}
@php
    use App\Models\EmployeeProfile;
    use App\Models\HrLeaveType;

    $isNew = $type === null;
    $start = $start ?? null;
    $defaults = $start === null ? [] : ['key' => $start->key, 'label' => $start->label, 'paid' => $start->paid, 'needs_balance' => $start->needsBalance, 'allowance_days' => $startDays ?? null, 'status' => HrLeaveType::CONFIRMED];
    $value = fn (string $field, mixed $default = null): mixed => $isNew ? old($field, $defaults[$field] ?? $default) : ($type->{$field} ?? $default);
    $number = fn (string $field): string => ($n = $value($field)) === null || $n === '' ? '' : rtrim(rtrim(number_format((float) $n, 1, '.', ''), '0'), '.');
@endphp
<div class="fields">
    @if ($isNew)
        <div class="field">
            <label for="lt-key-{{ $key }}">Key</label>
            <input id="lt-key-{{ $key }}" name="key" maxlength="20" pattern="[a-z][a-z0-9_]*" value="{{ $value('key') }}" placeholder="paternity" required @readonly($start !== null)>
            <span class="meta">{{ $start !== null ? 'This is what ties your change to the default kind, so it stays as it is.' : 'A short name for the system: small letters, digits and underscores.' }}</span>
        </div>
    @endif
    <div class="field">
        <label for="lt-label-{{ $key }}">Name staff see</label>
        <input id="lt-label-{{ $key }}" name="label" maxlength="80" value="{{ $value('label') }}" required>
    </div>
    <div class="field">
        <label for="lt-country-{{ $key }}">Country code (blank = all countries)</label>
        <input id="lt-country-{{ $key }}" name="country" maxlength="2" value="{{ $value('country') }}" placeholder="AE" style="text-transform:uppercase">
    </div>
    <div class="field">
        <label for="lt-company-{{ $key }}">Only for one company (optional)</label>
        <select id="lt-company-{{ $key }}" name="company_id">
            <option value="">Every company in the country</option>
            @foreach ($companies as $company)
                <option value="{{ $company->id }}" @selected((int) $value('company_id') === $company->id)>{{ $company->name }} ({{ $company->country }})</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label for="lt-counting-{{ $key }}">Days counted in</label>
        <select id="lt-counting-{{ $key }}" name="counting">
            @foreach (HrLeaveType::COUNTING as $option => $text)
                <option value="{{ $option }}" @selected($value('counting', 'inherit') === $option)>{{ $text }}</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label for="lt-allowance-{{ $key }}">Days a year (blank = no yearly allowance)</label>
        <input id="lt-allowance-{{ $key }}" name="allowance_days" type="number" min="0" max="999" step="0.5" value="{{ $number('allowance_days') }}">
    </div>
    <div class="field">
        <label for="lt-paid-{{ $key }}">Pay while away</label>
        <select id="lt-paid-{{ $key }}" name="paid">
            @foreach (HrLeaveType::PAID as $option => $text)
                <option value="{{ $option }}" @selected($value('paid', 'full') === $option)>{{ $text }}</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label for="lt-gender-{{ $key }}">Only for (optional)</label>
        <select id="lt-gender-{{ $key }}" name="gender">
            <option value="">Everyone</option>
            @foreach (EmployeeProfile::GENDERS as $option => $text)
                <option value="{{ $option }}" @selected($value('gender') === $option)>{{ $text }} staff</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label for="lt-service-{{ $key }}">Months of service needed (blank = none)</label>
        <input id="lt-service-{{ $key }}" name="min_service_months" type="number" min="0" max="600" step="1" value="{{ $value('min_service_months') }}">
    </div>
    <div class="field">
        <label for="lt-max-{{ $key }}">Most days in one request (blank = no limit)</label>
        <input id="lt-max-{{ $key }}" name="max_days" type="number" min="0.5" max="999" step="0.5" value="{{ $number('max_days') }}">
    </div>
    <div class="field">
        <label for="lt-over-{{ $key }}">Document needed for requests longer than (days)</label>
        <input id="lt-over-{{ $key }}" name="attachment_over_days" type="number" min="0" max="99" step="0.5" value="{{ $number('attachment_over_days') }}" placeholder="2">
        <span class="meta">Used only when a document is needed. Blank = every request. Sick leave commonly asks for a certificate after 2 days.</span>
    </div>
    <div class="field">
        <label for="lt-encash-max-{{ $key }}">Most days paid out in a year (blank = no limit)</label>
        <input id="lt-encash-max-{{ $key }}" name="encash_max_days" type="number" min="0.5" max="999" step="0.5" value="{{ $number('encash_max_days') }}">
        <span class="meta">Used only when the leave can be paid out.</span>
    </div>
    <div class="field">
        <label for="lt-status-{{ $key }}">Status</label>
        <select id="lt-status-{{ $key }}" name="status">
            @foreach (HrLeaveType::STATUSES as $option => $text)
                <option value="{{ $option }}" @selected($value('status', HrLeaveType::DRAFT) === $option)>{{ $text }}</option>
            @endforeach
        </select>
        <span class="meta">Staff are offered a kind of leave only once it is confirmed.</span>
    </div>
</div>
<p>
    <label><input type="checkbox" name="needs_balance" value="1" @checked($value('needs_balance', false))> Uses a balance (the yearly allowance)</label><br>
    <label><input type="checkbox" name="needs_attachment" value="1" @checked($value('needs_attachment', false))> Needs a supporting document, such as a medical certificate</label><br>
    <label><input type="checkbox" name="half_day_allowed" value="1" @checked($value('half_day_allowed', true))> Can be taken as a half day</label><br>
    <label><input type="checkbox" name="encashable" value="1" @checked($value('encashable', false))> Can be paid out (HR with access to pay records it, someone else approves)</label><br>
    <label><input type="checkbox" name="is_active" value="1" @checked($value('is_active', true))> Active</label>
</p>
