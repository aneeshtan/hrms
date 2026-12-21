{{-- Added to the exit page: the company assets the leaver still holds. The final settlement is not finalised while any
     are out, unless HR records an override with a reason. Expects $separation, $person. --}}
@php $leaverAssets = app(\App\Hr\Assets\Assets::class)->heldBy($person); @endphp
<div class="card" id="assets">
    <h2>Company assets @if ($leaverAssets->isNotEmpty())<span class="pill {{ $separation->asset_override_at ? 'pill-gray' : 'pill-amber' }}">{{ $leaverAssets->count() }} still out</span>@else<span class="pill pill-green">All back</span>@endif</h2>
    @if ($leaverAssets->isEmpty())
        <p class="muted">{{ $person->name }} holds no company assets.</p>
    @else
        <div class="scroll">
            <table>
                <thead><tr><th>Kind</th><th>Tag</th><th>Description</th><th>Since</th></tr></thead>
                <tbody>
                    @foreach ($leaverAssets as $leaverAsset)
                        <tr>
                            <td>{{ $leaverAsset->kind }}</td>
                            <td><a href="{{ route('hr.organisation.assets.index', ['asset' => $leaverAsset->id]) }}#asset">{{ $leaverAsset->tag }}</a></td>
                            <td>{{ $leaverAsset->description ?? '—' }}</td>
                            <td>{{ $leaverAsset->issued_on?->format('j M Y') ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($separation->asset_override_at)
            <p>Cleared without them by {{ \App\Models\User::query()->whereKey($separation->asset_override_by)->value('name') ?? 'HR' }} on {{ $separation->asset_override_at->format('j M Y') }}: {{ $separation->asset_override_reason }}</p>
        @else
            <p>The final settlement waits until each one is returned or written off. Open an asset to record it.</p>
            <details class="hr-action">
                <summary>Clear the exit without them</summary>
                <form method="POST" action="{{ route('hr.exits.assets-override', $separation) }}">
                    @csrf
                    <div class="field"><label for="asset-override-reason">Why</label><input id="asset-override-reason" name="reason" maxlength="300" required placeholder="e.g. Cost deducted from the final settlement"></div>
                    <button type="submit">Record the override</button>
                </form>
                <p class="meta">The override and its reason are kept in the audit log.</p>
            </details>
        @endif
    @endif
</div>
