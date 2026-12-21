<x-layouts.app title="Load earlier ratings">
    @include('hr.partials.nav')
    <p><a href="{{ route('hr.performance.index') }}#import">Back to Performance</a></p>
    <h1>Load earlier ratings: check</h1>
    <p class="muted">Nothing is saved yet. {{ count($checked['ratings']) }} of {{ $checked['total'] }} {{ $checked['total'] === 1 ? 'row is' : 'rows are' }} ready to save.</p>

    @if ($checked['errors'] !== [])
        <div class="card">
            <h2>Problems ({{ count($checked['errors']) }})</h2>
            <p class="muted">Rows with a problem are left out. Fix them in the file and upload it again, or apply the rows that are ready.</p>
            <div class="scroll">
                <table>
                    <thead><tr><th>Row</th><th>Column</th><th>Problem</th></tr></thead>
                    <tbody>
                        @foreach ($checked['errors'] as $error)
                            <tr><td>{{ $error['row'] }}</td><td>{{ $error['column'] }}</td><td>{{ $error['problem'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if ($checked['ratings'] !== [])
        <div class="card">
            <h2>Ready to save ({{ count($checked['ratings']) }})</h2>
            <div class="scroll">
                <table>
                    <thead><tr><th>Row</th><th>Person</th><th>Year</th><th>Rating</th><th>Replaces</th></tr></thead>
                    <tbody>
                        @foreach ($checked['ratings'] as $row)
                            <tr><td>{{ $row['row'] }}</td><td>{{ $row['name'] }}</td><td>{{ $row['year'] }}</td><td>{{ number_format($row['rating'], 1) }}</td><td>{{ $row['replaces'] === null ? '—' : number_format($row['replaces'], 1) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <form method="POST" action="{{ route('hr.performance.ratings.apply') }}" data-confirm="Save these ratings?">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                <button type="submit" class="primary">Save {{ count($checked['ratings']) }} {{ count($checked['ratings']) === 1 ? 'rating' : 'ratings' }}</button>
            </form>
        </div>
    @endif
</x-layouts.app>
