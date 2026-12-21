<x-layouts.app title="Compare job descriptions">
    @include('hr.rewards.partials.top', ['heading' => 'Compare job descriptions', 'intro' => $a->title.' beside '.$b->title.'.'])

    <div class="card">
        <div class="scroll">
            <table>
                <thead><tr><th></th><th>{{ $a->title }}</th><th>{{ $b->title }}</th><th>Difference</th></tr></thead>
                <tbody>
                    <tr><th scope="row">Department</th><td>{{ $a->department?->name ?? '—' }}</td><td>{{ $b->department?->name ?? '—' }}</td><td></td></tr>
                    <tr><th scope="row">Grade</th><td>{{ $a->suggestedGrade?->code ?? '—' }}</td><td>{{ $b->suggestedGrade?->code ?? '—' }}</td><td></td></tr>
                    @foreach ($factors as $factor => $row)
                        @php $left = (int) ($a->scores[$factor] ?? 0); $right = (int) ($b->scores[$factor] ?? 0); @endphp
                        <tr><th scope="row">{{ $row['label'] }} (of {{ $row['max'] }})</th><td>{{ $left }}</td><td>{{ $right }}</td><td>{{ $right - $left > 0 ? '+' : '' }}{{ $right - $left }}</td></tr>
                    @endforeach
                    <tr><th scope="row">Total points</th><td><strong>{{ $a->points }}</strong></td><td><strong>{{ $b->points }}</strong></td><td>{{ $b->points - $a->points > 0 ? '+' : '' }}{{ $b->points - $a->points }}</td></tr>
                    <tr><th scope="row">Description</th><td style="vertical-align:top;white-space:pre-line">{{ $a->body }}</td><td style="vertical-align:top;white-space:pre-line">{{ $b->body }}</td><td></td></tr>
                </tbody>
            </table>
        </div>
        <p><a href="{{ route('hr.rewards.jobs') }}#compare">Compare others</a></p>
    </div>
</x-layouts.app>
