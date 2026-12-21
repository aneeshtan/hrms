{{-- Added to the staff file page: the person's door scanner User ID, which links their attendance. HR sets it; the
     person sees it. Expects $person, $file, $own, $manages. --}}
@if ($own || $manages)
    <div class="card" id="attendance">
        <h2>Door scanner</h2>
        <p>Scanner User ID: {{ $file?->scanner_user_id ?? 'not linked yet' }}. <a href="{{ route('hr.attendance.index') }}">Attendance</a></p>
        @if ($manages)
            <form method="POST" action="{{ route('hr.attendance.scanner-id.update', $person) }}" class="row">
                @csrf @method('PUT')
                <label for="scanner-user-id">User ID in BioStar</label>
                <input id="scanner-user-id" type="text" name="scanner_user_id" maxlength="40" value="{{ old('scanner_user_id', $file?->scanner_user_id) }}">
                <button type="submit" class="primary">Save</button>
            </form>
            <p class="meta">Leave it blank to unlink. Days already read for the ID are attached when it is saved.</p>
        @endif
    </div>
@endif
