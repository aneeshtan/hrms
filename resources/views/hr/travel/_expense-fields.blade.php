{{-- One expense with its invoices and receipts: the first one when a claim is started, and each one added to it. $key keeps the ids apart, $categories are the kinds it can be, $conversion the local currency and rates, and $typed says whether what was typed belongs to this form. --}}
@php $was = fn (string $field, mixed $default = null) => ($typed ?? true) ? old($field, $default) : $default; @endphp
<div class="fields" data-fx="{{ json_encode($conversion) }}">
    <div class="field">
        <label for="{{ $key }}-date">Date of the expense</label>
        <input id="{{ $key }}-date" type="date" name="spent_on" required max="{{ $today->toDateString() }}" value="{{ $was('spent_on') }}">
    </div>
    <div class="field">
        <label for="{{ $key }}-category">Category</label>
        <select id="{{ $key }}-category" name="category" required>
            @foreach ($categories as $value => $label)
                <option value="{{ $value }}" @selected($was('category') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label for="{{ $key }}-amount">Amount</label>
        <x-hr.money-input id="{{ $key }}-amount" name="amount" :value="$was('amount')" :currency="null" currency-from="#{{ $key }}-currency" required />
    </div>
    <div class="field">
        <label for="{{ $key }}-currency">Currency</label>
        <select id="{{ $key }}-currency" name="currency" required data-no-search>
            @foreach (array_keys($conversion['rates']) as $code)
                <option value="{{ $code }}" @selected($was('currency', $conversion['local']) === $code)>{{ $code }}</option>
            @endforeach
        </select>
    </div>
</div>
<p class="meta hr-fx-note" data-fx-note aria-live="polite">Paid in {{ $conversion['local'] }}. Another currency is converted for you.</p>
<div class="fields">
    <div class="field">
        <label for="{{ $key }}-description">Description (optional)</label>
        <input id="{{ $key }}-description" name="description" maxlength="200" value="{{ $was('description') }}">
    </div>
    <div class="field">
        <label for="{{ $key }}-documents">Invoices and receipts</label>
        <input id="{{ $key }}-documents" type="file" name="documents[]" multiple accept=".pdf,.jpg,.jpeg,.png">
        <span class="meta">PDF, JPG or PNG. Choose up to {{ \App\Hr\Travel\ExpenseClaims::MAX_FILES }} files at once, {{ (int) (config('hr.documents.max_bytes') / 1048576) }} MB each.</span>
    </div>
</div>
