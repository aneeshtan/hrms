{{-- The fields of a position. Expects $position (or null), $key, $companies, $departments, $grades, $parents. --}}
@php
    use App\Models\HrPosition;

    $value = fn (string $field) => old($field, $position?->{$field} instanceof \DateTimeInterface ? $position->{$field}->format('Y-m-d') : $position?->{$field});
@endphp
<div class="fields">
    <div class="field"><label for="pos-{{ $key }}-title">Title</label><input id="pos-{{ $key }}-title" name="title" maxlength="160" required value="{{ $value('title') }}" placeholder="e.g. Sales manager, Dubai"></div>
    <div class="field">
        <label for="pos-{{ $key }}-company">Company or branch</label>
        <select id="pos-{{ $key }}-company" name="company_id" required>
            <option value="">Choose…</option>
            @foreach ($companies as $company)
                <option value="{{ $company->id }}" @selected((int) $value('company_id') === $company->id)>{{ $company->name }} ({{ $company->country }})</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label for="pos-{{ $key }}-department">Department</label>
        <select id="pos-{{ $key }}-department" name="department_id">
            <option value="">None</option>
            @foreach ($departments as $department)
                <option value="{{ $department->id }}" @selected((int) $value('department_id') === $department->id)>{{ $department->name }}</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label for="pos-{{ $key }}-grade">Grade</label>
        <select id="pos-{{ $key }}-grade" name="grade_id">
            <option value="">None</option>
            @foreach ($grades as $grade)
                <option value="{{ $grade->id }}" @selected((int) $value('grade_id') === $grade->id)>{{ $grade->code }} · {{ $grade->name }}</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label for="pos-{{ $key }}-parent">Reports to position</label>
        <select id="pos-{{ $key }}-parent" name="reports_to_position_id">
            <option value="">None</option>
            @foreach ($parents as $parent)
                @continue($position !== null && $parent->id === $position->id)
                <option value="{{ $parent->id }}" @selected((int) $value('reports_to_position_id') === $parent->id)>{{ $parent->title }}</option>
            @endforeach
        </select>
    </div>
    <div class="field"><label for="pos-{{ $key }}-headcount">People budgeted</label><input id="pos-{{ $key }}-headcount" name="headcount" type="number" min="1" max="500" required value="{{ $value('headcount') ?? 1 }}"></div>
    <div class="field">
        <label for="pos-{{ $key }}-status">Status</label>
        <select id="pos-{{ $key }}-status" name="status" data-no-search>
            @foreach (HrPosition::STATUSES as $status => $label)
                <option value="{{ $status }}" @selected(($value('status') ?? HrPosition::OPEN) === $status)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="field"><label for="pos-{{ $key }}-from">In force from</label><input id="pos-{{ $key }}-from" name="starts_on" type="date" value="{{ $value('starts_on') }}"></div>
    <div class="field"><label for="pos-{{ $key }}-to">Until</label><input id="pos-{{ $key }}-to" name="ends_on" type="date" value="{{ $value('ends_on') }}"></div>
</div>
<p class="meta">An open position shows as filled once every seat is taken. A frozen one keeps its people but takes nobody new; close a position once nobody fills it.</p>
