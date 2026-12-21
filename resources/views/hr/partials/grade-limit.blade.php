{{-- Which grades a policy or course is for. $limited is the one being changed, or null for a new one; $grades are the names by id. --}}
@if ($grades !== [])
    @php
        // A page with several of these forms passes no keepsOld: what was typed in one must not fill the others.
        $typed = ($limited === null || ($keepsOld ?? false)) && old('grade_mode') !== null;
        $savedMode = $limited?->limitsGrades() ? ($limited->grades_excluded ? 'except' : 'only') : 'all';
        $gradeMode = $typed ? old('grade_mode') : $savedMode;
        $gradeIds = array_map(intval(...), (array) ($typed ? old('grade_ids', []) : $limited?->grade_ids));
    @endphp
    <fieldset class="hr-grades">
        <legend>Grades</legend>
        <div class="hr-grades-row">
            @foreach (['all' => 'Every grade', 'only' => 'Only some grades', 'except' => 'Every grade except some'] as $mode => $label)
                <label><input type="radio" name="grade_mode" value="{{ $mode }}" @checked($gradeMode === $mode)> {{ $label }}</label>
            @endforeach
        </div>
        <div class="hr-grades-list">
            <p class="meta hr-grades-only">Tick the grades it is for. Someone with no grade on their file is left out.</p>
            <p class="meta hr-grades-except">Tick the grades to leave out. Someone with no grade on their file is still included.</p>
            <div class="hr-grades-row">
                @foreach ($grades as $id => $name)
                    <label><input type="checkbox" name="grade_ids[]" value="{{ $id }}" @checked(in_array($id, $gradeIds, true))> {{ $name }}</label>
                @endforeach
            </div>
        </div>
    </fieldset>
@endif
