{{-- The fields of one goal. Expects $goal (or null for a new one), $prefix for unique ids and $parents. --}}
<div class="fields">
    <div class="field"><label for="{{ $prefix }}-title">Goal</label><input id="{{ $prefix }}-title" name="title" maxlength="200" value="{{ $goal?->title }}" required></div>
    <div class="field"><label for="{{ $prefix }}-measure">How it is measured (KPI)</label><input id="{{ $prefix }}-measure" name="measure" maxlength="300" value="{{ $goal?->measure }}"></div>
    <div class="field"><label for="{{ $prefix }}-weight">Weight %</label><input id="{{ $prefix }}-weight" type="number" name="weight" min="1" max="100" value="{{ $goal?->weight }}" required></div>
    <div class="field"><label for="{{ $prefix }}-due">Due date</label><input id="{{ $prefix }}-due" type="date" name="due_on" value="{{ $goal?->due_on?->toDateString() }}"></div>
    @if ($parents->isNotEmpty())
        <div class="field">
            <label for="{{ $prefix }}-parent">Under my manager's goal</label>
            <select id="{{ $prefix }}-parent" name="parent_id">
                <option value="">None</option>
                @foreach ($parents as $parent)
                    <option value="{{ $parent->id }}" @selected($goal?->parent_id === $parent->id)>{{ $parent->title }}</option>
                @endforeach
            </select>
        </div>
    @endif
</div>
