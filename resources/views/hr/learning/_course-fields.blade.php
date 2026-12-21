{{-- The details HR fills in for a course: used to add one ($course null) and to change one. --}}
@php
    $c = $course ?? null;
    $key = $c?->id ?? 'new';
    $value = fn (string $field, mixed $default = null) => $c === null ? old($field, $default) : old($field, $c->{$field} ?? $default);
@endphp
<div class="fields">
    <div class="field" style="flex:2"><label for="course-title-{{ $key }}">Title</label><input id="course-title-{{ $key }}" name="title" maxlength="160" required value="{{ $value('title') }}"></div>
    <div class="field"><label for="course-minutes-{{ $key }}">About how many minutes</label><input id="course-minutes-{{ $key }}" name="estimated_minutes" type="number" min="1" max="6000" value="{{ $value('estimated_minutes') }}"></div>
</div>
<div class="fields">
    <div class="field" style="flex:2"><label for="course-summary-{{ $key }}">Short summary</label><input id="course-summary-{{ $key }}" name="summary" maxlength="500" value="{{ $value('summary') }}"></div>
</div>
<div class="fields">
    <div class="field"><label for="course-pass-{{ $key }}">Pass mark (%)</label><input id="course-pass-{{ $key }}" name="pass_mark" type="number" min="1" max="100" required value="{{ $value('pass_mark', 80) }}"></div>
    <div class="field"><label for="course-attempts-{{ $key }}">Quiz attempts allowed</label><input id="course-attempts-{{ $key }}" name="max_attempts" type="number" min="1" max="50" placeholder="No limit" value="{{ $value('max_attempts') }}"></div>
    <div class="field"><label for="course-renew-{{ $key }}">Take again every (months)</label><input id="course-renew-{{ $key }}" name="renew_months" type="number" min="1" max="120" placeholder="Never" value="{{ $value('renew_months') }}"></div>
</div>
<div class="fields">
    <div class="field">
        <label for="course-department-{{ $key }}">Department</label>
        <select id="course-department-{{ $key }}" name="department_id">
            <option value="">Every department</option>
            @foreach ($departments as $department)
                <option value="{{ $department->id }}" @selected((int) $value('department_id') === $department->id)>{{ $department->name }}</option>
            @endforeach
        </select>
    </div>
    @if ($choices['countries'] !== [])
        <div class="field">
            <label for="course-country-{{ $key }}">Country</label>
            <select id="course-country-{{ $key }}" name="country_code">
                <option value="">Every country</option>
                @foreach ($choices['countries'] as $country)
                    <option value="{{ $country }}" @selected($value('country_code') === $country)>{{ $country }}</option>
                @endforeach
            </select>
        </div>
    @endif
    @if ($choices['companies'] !== [])
        <div class="field">
            <label for="course-company-{{ $key }}">Company</label>
            <select id="course-company-{{ $key }}" name="company_id">
                <option value="">Every company</option>
                @foreach ($choices['companies'] as $id => $name)
                    <option value="{{ $id }}" @selected((int) $value('company_id') === $id)>{{ $name }}</option>
                @endforeach
            </select>
        </div>
    @endif
</div>
@include('hr.partials.grade-limit', ['limited' => $c, 'grades' => $choices['grades'], 'keepsOld' => true])
<p class="meta">The course is for everyone unless you choose a limit. With more than one limit, a person must match all of them.</p>
<p>
    <input type="hidden" name="mandatory" value="0"><input type="hidden" name="day_one" value="0"><input type="hidden" name="any_order" value="0">
    <label><input type="checkbox" name="mandatory" value="1" @checked($value('mandatory'))> Mandatory: given to everyone it is for, due 30 days later</label><br>
    <label><input type="checkbox" name="day_one" value="1" @checked($value('day_one'))> First week: given to each new joiner, due 7 days after they join</label><br>
    <label><input type="checkbox" name="any_order" value="1" @checked($value('any_order'))> Steps can be taken in any order</label>
</p>
