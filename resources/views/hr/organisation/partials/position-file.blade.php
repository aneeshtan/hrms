{{-- Added to the staff file page: the position the person fills, when the group keeps positions. Everyone who reads
     the file sees it; HR who keeps the file puts the person in a position or takes them out of it. Expects $person,
     $file, $keeps. --}}
@php
    $positionsService = app(\App\Hr\Org\Positions::class);
    $filePosition = $file?->position_id === null ? null : \App\Models\HrPosition::query()->with('company:id,name')->find($file->position_id);
@endphp
@if ($filePosition !== null || $positionsService->inUse())
    <div class="card" id="position">
        <h2>Position</h2>
        @if ($filePosition)
            <p>
                @if (auth()->user()->can(\App\Hr\HrAccess::PERMISSION))
                    <a href="{{ route('hr.organisation.positions.index', ['position' => $filePosition->id]) }}#position">{{ $filePosition->title }}</a>
                @else
                    {{ $filePosition->title }}
                @endif
                · {{ $filePosition->company?->name }}
            </p>
        @else
            <p class="muted">No position named.</p>
        @endif
        @if ($keeps)
            @php $positionChoices = $positionsService->choicesFor(auth()->user(), $file?->position_id); @endphp
            <form method="POST" action="{{ route('hr.people.position', $person) }}" class="row">
                @csrf @method('PUT')
                <label for="file-position">Fills position</label>
                <select id="file-position" name="position_id">
                    <option value="">None</option>
                    @foreach ($positionChoices as $choice)
                        <option value="{{ $choice['id'] }}" @selected($file?->position_id === $choice['id'])>{{ $choice['label'] }} ({{ $choice['free'] }} free)</option>
                    @endforeach
                </select>
                <button type="submit" class="primary">Save</button>
            </form>
            <p class="meta">Only open positions of {{ $person->name }}'s own company or branch with a free seat take them. A transfer or promotion moves them through Movements instead.</p>
        @endif
    </div>
@endif
