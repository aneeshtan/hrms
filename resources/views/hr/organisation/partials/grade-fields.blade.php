{{-- The fields of a grade, for the add form ($grade null) and each change form. --}}
<div class="fields">
    <div class="field"><label for="gr-code-{{ $key }}">Grade</label><input id="gr-code-{{ $key }}" name="code" maxlength="10" placeholder="e.g. A" value="{{ $grade?->code }}" required></div>
    <div class="field"><label for="gr-name-{{ $key }}">Name</label><input id="gr-name-{{ $key }}" name="name" maxlength="80" value="{{ $grade?->name }}" required></div>
    <div class="field"><label for="gr-from-{{ $key }}">Position class from</label><input id="gr-from-{{ $key }}" name="position_class_from" type="number" min="0" max="999" value="{{ $grade?->position_class_from }}"></div>
    <div class="field"><label for="gr-to-{{ $key }}">Position class to</label><input id="gr-to-{{ $key }}" name="position_class_to" type="number" min="0" max="999" value="{{ $grade?->position_class_to }}"></div>
    <div class="field"><label for="gr-band-{{ $key }}">Band</label><input id="gr-band-{{ $key }}" name="band" maxlength="40" value="{{ $grade?->band }}"></div>
    <div class="field"><label for="gr-level-{{ $key }}">Career level</label><input id="gr-level-{{ $key }}" name="career_level" maxlength="60" value="{{ $grade?->career_level }}"></div>
    <div class="field"><label for="gr-notice-{{ $key }}">Notice period, months</label><input id="gr-notice-{{ $key }}" name="notice_months" type="number" min="0" max="12" value="{{ $grade?->notice_months ?? 1 }}" required></div>
    <div class="field"><label for="gr-leave-{{ $key }}">Annual leave, days a year (blank = company-wide)</label><input id="gr-leave-{{ $key }}" name="annual_leave_days" type="number" min="0" max="99" step="0.5" value="{{ $grade?->annual_leave_days }}"></div>
    <div class="field"><label for="gr-bonus-{{ $key }}">Bonus, months of pay</label><input id="gr-bonus-{{ $key }}" name="bonus_months" type="number" min="0" max="24" step="0.01" value="{{ $grade?->bonus_months }}"></div>
    <div class="field"><label for="gr-order-{{ $key }}">Place in the list</label><input id="gr-order-{{ $key }}" name="sort_order" type="number" min="0" max="9999" value="{{ $grade?->sort_order }}"></div>
    @if ($grade !== null)
        <div class="field">
            <label for="gr-active-{{ $key }}">In use</label>
            <select id="gr-active-{{ $key }}" name="is_active">
                <option value="1" @selected($grade->is_active)>Active</option>
                <option value="0" @selected(! $grade->is_active)>Not active</option>
            </select>
        </div>
    @endif
</div>
