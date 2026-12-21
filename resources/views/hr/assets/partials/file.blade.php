{{-- Added to the staff file page: the company assets the person holds now. The person, their manager and HR read it;
     the value of an asset is never shown here. Expects $person, $own, $manages. --}}
@php $heldAssets = app(\App\Hr\Assets\Assets::class)->heldBy($person); @endphp
@if ($heldAssets->isNotEmpty() || $manages)
    <div class="card" id="assets">
        <h2>Company assets ({{ $heldAssets->count() }})</h2>
        @if ($heldAssets->isEmpty())
            <p class="muted">{{ $own ? 'You hold' : $person->name.' holds' }} no company assets.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Kind</th><th>Tag</th><th>Description</th><th>Since</th><th>Condition when issued</th></tr></thead>
                    <tbody>
                        @foreach ($heldAssets as $heldAsset)
                            <tr>
                                <td>{{ $heldAsset->kind }}</td>
                                <td>@if ($manages)<a href="{{ route('hr.organisation.assets.index', ['asset' => $heldAsset->id]) }}#asset">{{ $heldAsset->tag }}</a>@else{{ $heldAsset->tag }}@endif</td>
                                <td>{{ $heldAsset->description ?? '—' }}</td>
                                <td>{{ $heldAsset->issued_on?->format('j M Y') ?? '—' }}</td>
                                <td>{{ $heldAsset->condition ? (\App\Models\HrAsset::CONDITIONS[$heldAsset->condition] ?? $heldAsset->condition) : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($own)<p class="meta">Hand these back to HR when you leave. Tell HR at once if one is lost or damaged.</p>@endif
        @endif
        @if ($manages)
            <p class="meta">Issue and take back assets on <a href="{{ route('hr.organisation.assets.index') }}">Organisation, Assets</a>.</p>
        @endif
    </div>
@endif
