{{-- The builder's fields: columns, filters, conditions, grouping and sort. $values holds the report as saved or asked. --}}
@php
    use App\Hr\Reports\Builder\Column;
    use App\Hr\Reports\Builder\ReportDefinition;
    use App\Http\Controllers\Hr\ReportBuilderController;

    $chosen = (array) ($values['columns'] ?? []);
    $conditions = array_values((array) ($values['conditions'] ?? []));
    $conditionRows = max(3, count($conditions));
@endphp
<input type="hidden" name="dataset" value="{{ $dataset->key() }}">

<fieldset>
    <legend>Columns</legend>
    <div class="hr-builder-columns">
        @foreach ($columns as $key => $column)
            <label>
                <input type="checkbox" name="columns[]" value="{{ $key }}" @checked(in_array($key, $chosen, true))>
                {{ $column->label }}
                @if ($column->audience === Column::PAY)<span class="pill pill-amber">Pay</span>@endif
            </label>
        @endforeach
    </div>
    @error('columns')<p class="errors">{{ $message }}</p>@enderror
</fieldset>

<h3>Filters</h3>
<div class="fields">
    <div class="field">
        <label for="report-company">Company or branch</label>
        <select id="report-company" name="company_id">
            <option value="">All</option>
            @foreach ($companies as $company)
                <option value="{{ $company->id }}" @selected((int) ($values['company_id'] ?? 0) === $company->id)>{{ ReportBuilderController::companyLabel($company, $companies) }}</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label for="report-country">Country</label>
        <select id="report-country" name="country">
            <option value="">All</option>
            @foreach ($countries as $country)
                <option value="{{ $country }}" @selected(($values['country'] ?? null) === $country)>{{ $country }}</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label for="report-department">Department</label>
        <select id="report-department" name="department_id">
            <option value="">All</option>
            @foreach ($departments as $id => $name)
                <option value="{{ $id }}" @selected((int) ($values['department_id'] ?? 0) === $id)>{{ $name }}</option>
            @endforeach
        </select>
    </div>
    @if ($dateLabel !== null)
        <div class="field">
            <label for="report-from">{{ $dateLabel }} from</label>
            <input id="report-from" name="date_from" type="date" value="{{ $values['date_from'] ?? '' }}">
            @error('date_from')<p class="errors">{{ $message }}</p>@enderror
        </div>
        <div class="field">
            <label for="report-to">{{ $dateLabel }} to</label>
            <input id="report-to" name="date_to" type="date" value="{{ $values['date_to'] ?? '' }}">
            @error('date_to')<p class="errors">{{ $message }}</p>@enderror
        </div>
    @endif
    @if ($statuses !== [])
        <div class="field">
            <label for="report-status">Status</label>
            <select id="report-status" name="status">
                <option value="">All</option>
                @foreach ($statuses as $key => $label)
                    <option value="{{ $key }}" @selected(($values['status'] ?? null) === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
    @endif
    @if ($dataset->usesYear())
        <div class="field">
            <label for="report-year">Year</label>
            <select id="report-year" name="year">
                @foreach ($years as $year)
                    <option value="{{ $year }}" @selected((int) ($values['year'] ?? now()->year) === $year)>{{ $year }}</option>
                @endforeach
            </select>
        </div>
    @endif
</div>
@if ($dataset->maxDays() !== null)
    <p class="muted">{{ $dataset->label() }} covers at most {{ $dataset->maxDays() }} days at a time; with no dates it covers this month so far.</p>
@endif

<h3>Conditions</h3>
<p class="muted">Only rows that meet every condition are listed. Leave a row empty to skip it.</p>
@for ($index = 0; $index < $conditionRows; $index++)
    @php $condition = $conditions[$index] ?? []; @endphp
    <div class="hr-builder-condition">
        <select name="conditions[{{ $index }}][column]" aria-label="Condition {{ $index + 1 }}: column">
            <option value="">Column…</option>
            @foreach ($columns as $key => $column)
                <option value="{{ $key }}" @selected(($condition['column'] ?? null) === $key)>{{ $column->label }}</option>
            @endforeach
        </select>
        <select name="conditions[{{ $index }}][op]" aria-label="Condition {{ $index + 1 }}: comparison">
            @foreach ($operators as $key => $label)
                <option value="{{ $key }}" @selected(($condition['op'] ?? 'eq') === $key)>{{ $label }}</option>
            @endforeach
        </select>
        <input name="conditions[{{ $index }}][value]" value="{{ $condition['value'] ?? '' }}" maxlength="100" aria-label="Condition {{ $index + 1 }}: value" placeholder="Value (a date as YYYY-MM-DD)">
    </div>
    @foreach (['column', 'op', 'value'] as $part)
        @error('conditions.'.$index.'.'.$part)<p class="errors">{{ $message }}</p>@enderror
    @endforeach
@endfor

<h3>Group and sort</h3>
<div class="fields">
    <div class="field">
        <label for="report-group">Group rows by</label>
        <select id="report-group" name="group_by">
            <option value="">Do not group: list every row</option>
            @foreach ($groupable as $key => $column)
                <option value="{{ $key }}" @selected(($values['group_by'] ?? null) === $key)>{{ $column->label }}{{ $column->type === Column::DATE ? ' (by month)' : '' }}</option>
            @endforeach
        </select>
        @error('group_by')<p class="errors">{{ $message }}</p>@enderror
    </div>
    <div class="field">
        <label for="report-aggregate">For each group</label>
        <select id="report-aggregate" name="aggregate">
            @foreach (ReportDefinition::AGGREGATES as $key => $label)
                <option value="{{ $key }}" @selected(($values['aggregate'] ?? 'count') === $key)>{{ $key === 'count' ? 'Count the rows' : $label.' of…' }}</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label for="report-measure">Column to add up or average</label>
        <select id="report-measure" name="aggregate_column">
            <option value="">—</option>
            @foreach ($measurable as $key => $column)
                <option value="{{ $key }}" @selected(($values['aggregate_column'] ?? null) === $key)>{{ $column->label }}</option>
            @endforeach
        </select>
        @error('aggregate_column')<p class="errors">{{ $message }}</p>@enderror
    </div>
    <div class="field">
        <label for="report-sort">Sort by</label>
        <select id="report-sort" name="sort">
            <option value="">As usual</option>
            <optgroup label="When grouped">
                <option value="_group" @selected(($values['sort'] ?? null) === '_group')>The group</option>
                <option value="_count" @selected(($values['sort'] ?? null) === '_count')>The count</option>
                <option value="_value" @selected(($values['sort'] ?? null) === '_value')>The sum or average</option>
            </optgroup>
            <optgroup label="When listing rows">
                @foreach ($columns as $key => $column)
                    <option value="{{ $key }}" @selected(($values['sort'] ?? null) === $key)>{{ $column->label }}</option>
                @endforeach
            </optgroup>
        </select>
        @error('sort')<p class="errors">{{ $message }}</p>@enderror
    </div>
    <div class="field">
        <label for="report-direction">Order</label>
        <select id="report-direction" name="direction">
            <option value="asc" @selected(($values['direction'] ?? 'asc') === 'asc')>A to Z, smallest first</option>
            <option value="desc" @selected(($values['direction'] ?? 'asc') === 'desc')>Z to A, largest first</option>
        </select>
    </div>
</div>
