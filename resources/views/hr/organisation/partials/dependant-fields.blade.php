{{-- The fields of a dependant, for the add form ($dependant null) and each change form. --}}
@php use App\Models\EmployeeDependant; @endphp
<div class="fields">
    <div class="field"><label for="dep-name-{{ $key }}">Full name</label><input id="dep-name-{{ $key }}" name="name" maxlength="120" value="{{ $dependant?->name }}" required></div>
    <div class="field">
        <label for="dep-relation-{{ $key }}">Relation</label>
        <select id="dep-relation-{{ $key }}" name="relation" required>
            @foreach (EmployeeDependant::RELATIONS as $value => $label)
                <option value="{{ $value }}" @selected($dependant?->relation === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="field"><label for="dep-dob-{{ $key }}">Date of birth</label><input id="dep-dob-{{ $key }}" name="date_of_birth" type="date" value="{{ $dependant?->date_of_birth?->toDateString() }}"></div>
    <div class="field">
        <label for="dep-nominee-{{ $key }}">Nominee</label>
        <select id="dep-nominee-{{ $key }}" name="is_nominee">
            <option value="0" @selected(! $dependant?->is_nominee)>No</option>
            <option value="1" @selected((bool) $dependant?->is_nominee)>Yes</option>
        </select>
    </div>
</div>
