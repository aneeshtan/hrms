<x-layouts.app title="Job evaluation">
    @include('hr.rewards.partials.top', ['heading' => 'Job evaluation', 'intro' => 'A library of job descriptions scored by points. The points of each factor add up, and the bands below turn the total into a suggested grade.'])

    <div class="card" id="library">
        <h2>Job descriptions ({{ $descriptions->count() }})</h2>
        @if ($descriptions->isEmpty())
            <p class="muted">The library is empty.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Title</th><th>Department</th><th>Points</th><th>Grade</th><th>People</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($descriptions as $description)
                            <tr>
                                <td>{{ $description->title }}</td>
                                <td>{{ $description->department?->name ?? '—' }}</td>
                                <td>{{ $description->points }}</td>
                                <td>{{ $description->suggestedGrade?->code ?? '—' }}</td>
                                <td>{{ $assigned[$description->id] ?? 0 }}</td>
                                <td><a href="{{ route('hr.rewards.jobs', ['edit' => $description->id]) }}#edit">Edit</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($editing)
            <div id="edit">
                <h3>Edit {{ $editing->title }}</h3>
                <form method="POST" action="{{ route('hr.rewards.jobs.update', $editing) }}">
                    @csrf @method('PUT')
                    @include('hr.rewards.partials.job-fields', ['description' => $editing, 'key' => 'jd-'.$editing->id])
                    <button type="submit" class="primary">Save</button>
                </form>
            </div>
        @endif

        <details class="hr-action" @if ($descriptions->isEmpty()) open @endif>
            <summary>Add a job description</summary>
            <form method="POST" action="{{ route('hr.rewards.jobs.store') }}">
                @csrf
                @include('hr.rewards.partials.job-fields', ['description' => null, 'key' => 'jd-new'])
                <button type="submit" class="primary">Add to the library</button>
            </form>
        </details>
    </div>

    @if ($descriptions->count() >= 2)
        <div class="card" id="compare">
            <h2>Compare two job descriptions</h2>
            <form method="GET" action="{{ route('hr.rewards.jobs.compare') }}">
                <div class="fields">
                    @foreach (['a' => 'First', 'b' => 'Second'] as $side => $label)
                        <div class="field">
                            <label for="cmp-{{ $side }}">{{ $label }}</label>
                            <select id="cmp-{{ $side }}" name="{{ $side }}">
                                @foreach ($descriptions as $description)<option value="{{ $description->id }}" @selected($side === 'b' && $loop->index === 1)>{{ $description->title }}</option>@endforeach
                            </select>
                        </div>
                    @endforeach
                </div>
                <button type="submit">Compare side by side</button>
            </form>
        </div>
    @endif

    <div class="card" id="assign">
        <h2>Give someone a job description</h2>
        <form method="POST" action="{{ route('hr.rewards.jobs.assign') }}">
            @csrf
            <div class="fields">
                <div class="field">
                    <label for="assign-member">Person</label>
                    <select id="assign-member" name="member" required>
                        @foreach ($staff as $member)<option value="{{ $member->id }}">{{ $member->name }}</option>@endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="assign-jd">Job description</label>
                    <select id="assign-jd" name="jd_id">
                        <option value="">None</option>
                        @foreach ($descriptions as $description)<option value="{{ $description->id }}">{{ $description->title }}</option>@endforeach
                    </select>
                </div>
            </div>
            <button type="submit" class="primary">Save</button>
        </form>
    </div>

    <div class="card" id="factors">
        <h2>Factors and grade bands</h2>
        <form method="POST" action="{{ route('hr.rewards.jobs.factors') }}">
            @csrf @method('PUT')
            <div class="fields">
                @foreach ($factors as $factor => $row)
                    <div class="field"><label for="factor-{{ $factor }}">Factor name</label><input id="factor-{{ $factor }}" name="factors[{{ $factor }}][label]" maxlength="60" value="{{ $row['label'] }}"></div>
                    <div class="field"><label for="factor-max-{{ $factor }}">Most points</label><input id="factor-max-{{ $factor }}" name="factors[{{ $factor }}][max]" type="number" min="0" max="1000" value="{{ $row['max'] }}" required></div>
                @endforeach
            </div>
            <h3>Grade bands</h3>
            <p class="meta">A job reaching a band's points is suggested that band's grade; the highest band reached wins.</p>
            @php $bandRows = array_pad($bands, count($bands) + 3, ['from' => null, 'grade_id' => null]); @endphp
            <div class="fields">
                @foreach ($bandRows as $index => $band)
                    <div class="field"><label for="band-from-{{ $index }}">From points</label><input id="band-from-{{ $index }}" name="bands[{{ $index }}][from]" type="number" min="0" max="10000" value="{{ $band['from'] }}"></div>
                    <div class="field">
                        <label for="band-grade-{{ $index }}">Grade</label>
                        <select id="band-grade-{{ $index }}" name="bands[{{ $index }}][grade_id]">
                            <option value="">—</option>
                            @foreach ($grades as $grade)<option value="{{ $grade->id }}" @selected($band['grade_id'] === $grade->id)>{{ $grade->code }} {{ $grade->name }}</option>@endforeach
                        </select>
                    </div>
                @endforeach
            </div>
            <button type="submit" class="primary">Save factors and bands</button>
        </form>
    </div>
</x-layouts.app>
