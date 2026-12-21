{{-- The fields of a job description with a score per factor. Expects $description (or null), $factors, $grades, $departments, $key. --}}
<div class="fields">
    <div class="field"><label for="{{ $key }}-title">Job title</label><input id="{{ $key }}-title" name="title" maxlength="120" value="{{ $description?->title }}" required></div>
    <div class="field">
        <label for="{{ $key }}-dept">Department</label>
        <select id="{{ $key }}-dept" name="department_id">
            <option value="">—</option>
            @foreach ($departments as $department)<option value="{{ $department->id }}" @selected($description?->department_id === $department->id)>{{ $department->name }}</option>@endforeach
        </select>
    </div>
    <div class="field">
        <label for="{{ $key }}-grade">Grade (empty to use the one the points suggest)</label>
        <select id="{{ $key }}-grade" name="suggested_grade_id">
            <option value="">From the points</option>
            @foreach ($grades as $grade)<option value="{{ $grade->id }}" @selected($description?->suggested_grade_id === $grade->id)>{{ $grade->code }} {{ $grade->name }}</option>@endforeach
        </select>
    </div>
    @foreach ($factors as $factor => $row)
        <div class="field"><label for="{{ $key }}-{{ $factor }}">{{ $row['label'] }}, 0 to {{ $row['max'] }}</label><input id="{{ $key }}-{{ $factor }}" name="scores[{{ $factor }}]" type="number" min="0" max="{{ $row['max'] }}" value="{{ $description?->scores[$factor] ?? 0 }}"></div>
    @endforeach
</div>
<div class="field"><label for="{{ $key }}-body">Job description</label><textarea id="{{ $key }}-body" name="body" rows="8" maxlength="20000">{{ $description?->body }}</textarea></div>
