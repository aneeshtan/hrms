@php
    $current = $policy->currentVersion;
    $stateLabel = ['signed' => 'Signed', 'to_sign' => 'Not signed', 'lapsed' => 'Signed over a year ago'];
@endphp
<x-layouts.app title="{{ $policy->title }}: who has signed">
    @include('hr.partials.nav')
    <h1>{{ $policy->title }}: who has signed</h1>
    <p class="muted"><a href="{{ route('hr.policies.index').'#policy-'.$policy->id }}">Policies</a> · Everyone this policy is for{{ $wholeGroup ? '' : ' among the people you look after' }}, and whether they have accepted the version in force{{ $current ? ' ('.$current->version_label.')' : '' }}.</p>

    <div class="card">
        @if ($counts !== null)
            <p><span class="pill {{ $counts['signed'] === $counts['for'] ? 'pill-green' : 'pill-amber' }}">{{ $counts['signed'] }} of {{ $counts['for'] }} signed</span></p>
        @endif
        @if ($rows->total() === 0)
            <p class="muted">Nobody on staff matches who this policy is for.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Person</th><th>Department</th><th>Status</th><th>Signed on</th></tr></thead>
                    <tbody>
                        @foreach ($rows as $entry)
                            <tr>
                                <td>{{ $entry['person']->name }}</td>
                                <td>{{ $entry['person']->department?->name ?? '—' }}</td>
                                <td><span class="pill {{ $entry['state'] === 'signed' ? 'pill-green' : 'pill-amber' }}">{{ $stateLabel[$entry['state']] }}</span></td>
                                <td>{{ $entry['signed_at']?->timezone(\App\Hr\WorkingCalendar::TIMEZONE)->format('j M Y H:i') ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($rows->lastPage() > 1)
                <nav class="row" style="gap:10px;justify-content:flex-end" aria-label="Pages">
                    @if ($rows->previousPageUrl())<a href="{{ $rows->previousPageUrl() }}">← Previous</a>@endif
                    <span>Page {{ $rows->currentPage() }} of {{ $rows->lastPage() }}</span>
                    @if ($rows->nextPageUrl())<a href="{{ $rows->nextPageUrl() }}">Next →</a>@endif
                </nav>
            @endif
        @endif
    </div>
</x-layouts.app>
