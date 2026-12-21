{{-- The result of checking an uploaded file. Expects $checked (errors, total), $count (rows that would be saved),
     $token, $applyRoute and $what (e.g. "ranges"). --}}
<div class="card" id="result">
    <h2>Result of the check</h2>
    <p>
        <span class="pill pill-gray">{{ $checked['total'] }} {{ $checked['total'] === 1 ? 'row' : 'rows' }} read</span>
        <span class="pill {{ $count === 0 ? 'pill-gray' : 'pill-green' }}">{{ $count }} {{ $what }} would be saved</span>
        @if (($checked['unchanged'] ?? 0) > 0)<span class="pill pill-gray">{{ $checked['unchanged'] }} already up to date</span>@endif
        @if ($checked['errors'] !== [])<span class="pill pill-red">{{ count($checked['errors']) }} {{ count($checked['errors']) === 1 ? 'problem' : 'problems' }}</span>@endif
    </p>
    <p class="muted">Nothing has been saved yet.</p>
    @if ($checked['errors'] !== [])
        <div class="scroll">
            <table>
                <thead><tr><th>Row</th><th>Column</th><th>Problem</th></tr></thead>
                <tbody>
                    @foreach ($checked['errors'] as $problem)
                        <tr><td>{{ $problem['row'] }}</td><td>{{ $problem['column'] }}</td><td>{{ $problem['problem'] }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="muted">Row 1 is the line of column names.</p>
    @endif
    @if ($token !== null)
        <form method="POST" action="{{ $applyRoute }}" data-confirm="Save {{ $count }} {{ $what }}?{{ $checked['errors'] !== [] ? ' The rows with a problem are left out.' : '' }}">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <button type="submit" class="primary">Save {{ $count }} {{ $what }}</button>
            <span class="muted">The checked file is held for 20 minutes.</span>
        </form>
    @else
        <p class="muted">There is nothing to save. Correct the file and check it again.</p>
    @endif
</div>
