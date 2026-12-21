{{-- Adds a shift ($shift null) or changes one. Expects $shiftCompanies. --}}
@php $prefix = 'shift-'.($shift?->id ?? 'new'); @endphp
<form method="POST" action="{{ $shift ? route('hr.attendance.shifts.update', $shift) : route('hr.attendance.shifts.store') }}">
    @csrf
    @if ($shift) @method('PUT') @endif
    <div class="fields">
        @unless ($shift)
            <div class="field">
                <label for="{{ $prefix }}-company">Company</label>
                <select id="{{ $prefix }}-company" name="company_id" required>
                    @foreach ($shiftCompanies as $company)<option value="{{ $company->id }}">{{ $company->name }}</option>@endforeach
                </select>
            </div>
        @endunless
        <div class="field"><label for="{{ $prefix }}-name">Name</label><input id="{{ $prefix }}-name" name="name" maxlength="60" value="{{ $shift?->name }}" required></div>
        <div class="field"><label for="{{ $prefix }}-start">Starts</label><input id="{{ $prefix }}-start" type="time" name="starts_at" value="{{ $shift?->starts_at }}" required></div>
        <div class="field"><label for="{{ $prefix }}-end">Ends</label><input id="{{ $prefix }}-end" type="time" name="ends_at" value="{{ $shift?->ends_at }}" required></div>
        <div class="field"><label for="{{ $prefix }}-break">Unpaid break (minutes)</label><input id="{{ $prefix }}-break" type="number" min="0" max="600" name="break_minutes" value="{{ $shift?->break_minutes ?? 0 }}"></div>
        <div class="field"><label for="{{ $prefix }}-grace">Grace (minutes)</label><input id="{{ $prefix }}-grace" type="number" min="0" max="180" name="grace_minutes" value="{{ $shift?->grace_minutes ?? 10 }}"></div>
        <div class="field">
            <label for="{{ $prefix }}-colour">Colour</label>
            <select id="{{ $prefix }}-colour" name="colour">
                @foreach (\App\Models\HrShift::COLOURS as $colour => $colourLabel)
                    <option value="{{ $colour }}" @selected(($shift?->colour ?? 'blue') === $colour)>{{ $colourLabel }}</option>
                @endforeach
            </select>
        </div>
    </div>
    @if ($shift)
        <label><input type="checkbox" name="is_active" value="1" @checked($shift->is_active)> In use</label>
    @endif
    <button type="submit">{{ $shift ? 'Save the shift' : 'Add the shift' }}</button>
</form>
