{{-- Organisation, Assets (App\Hr\Assets\Assets): company assets, who holds them, their history, and the forms to add,
     issue, take back and write off. Values are shown here only: this page is for HR. --}}
@php
    use App\Http\Controllers\Hr\AssetController;
    use App\Models\HrAsset;
    use App\Models\HrAssetEvent;

    $pill = [HrAsset::IN_STOCK => 'pill-blue', HrAsset::ISSUED => 'pill-green', HrAsset::LOST => 'pill-amber', HrAsset::WRITTEN_OFF => 'pill-gray'];
    $money = fn (HrAsset $asset): string => $asset->value === null ? '—' : ($asset->currency === 'USD' || $asset->currency === null ? '$' : $asset->currency.' ').number_format((float) $asset->value, 2);
@endphp
<x-layouts.app title="Assets">
    @include('hr.partials.nav')
    <h1>Organisation</h1>
    @include('hr.organisation.partials.tabs')
    <p class="muted">Laptops, phones, SIMs, access cards, vehicles and anything else the company lends its people: who holds what, since when and in what condition. A leaver's final settlement waits until what they hold is back or written off.</p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error') || $errors->any())
        <ul class="errors" role="alert">
            @if (session('hr_error'))<li>{{ session('hr_error') }}</li>@endif
            @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    @endif

    @if ($leaverCount > 0)
        <p class="card" role="note"><span class="pill pill-amber">{{ $leaverCount }}</span> {{ $leaverCount === 1 ? 'asset is' : 'assets are' }} still held by people who have left or are leaving. <a href="{{ route('hr.organisation.assets.index', ['show' => 'leavers']) }}#assets">Show them</a>.</p>
    @endif

    @if ($open)
        <div class="card" id="asset">
            <h2>{{ $open->kind }} {{ $open->tag }} <span class="pill {{ $pill[$open->status] ?? 'pill-gray' }}">{{ $open->statusLabel() }}</span></h2>
            <p>
                {{ $open->company?->name }}@if ($open->description) · {{ $open->description }}@endif @if ($open->serial) · Serial {{ $open->serial }}@endif · Value {{ $money($open) }}
            </p>
            @if ($open->status === HrAsset::ISSUED)
                <p>Held by <a href="{{ route('hr.people.file', $open->holder_id) }}#assets">{{ $open->holder?->name }}</a> since {{ $open->issued_on?->format('j M Y') }}@if ($open->condition), issued {{ mb_strtolower(HrAsset::CONDITIONS[$open->condition] ?? $open->condition) }}@endif.</p>
            @endif

            @if ($open->status === HrAsset::IN_STOCK)
                <details class="hr-action" open>
                    <summary>Issue it to someone</summary>
                    <form method="POST" action="{{ route('hr.organisation.assets.issue', $open) }}">
                        @csrf
                        <div class="fields">
                            <div class="field">@include('hr.partials.person-picker', ['name' => 'user_id', 'id' => 'asset-issue-person', 'label' => 'Person', 'required' => true, 'scope' => 'managed'])</div>
                            <div class="field"><label for="asset-issue-on">On</label><input id="asset-issue-on" name="on" type="date" required value="{{ old('on', $today->toDateString()) }}"></div>
                            <div class="field">
                                <label for="asset-issue-condition">Condition</label>
                                <select id="asset-issue-condition" name="condition" data-no-search>
                                    @foreach (HrAsset::CONDITIONS as $key => $label)
                                        <option value="{{ $key }}" @selected(old('condition', $open->condition ?? 'good') === $key)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="field"><label for="asset-issue-note">Note</label><input id="asset-issue-note" name="note" maxlength="300" value="{{ old('note') }}"></div>
                        </div>
                        <button type="submit" class="primary">Issue</button>
                    </form>
                </details>
            @endif
            @if ($open->status === HrAsset::ISSUED)
                <details class="hr-action" open>
                    <summary>Take it back</summary>
                    <form method="POST" action="{{ route('hr.organisation.assets.return', $open) }}">
                        @csrf
                        <div class="fields">
                            <div class="field"><label for="asset-back-on">On</label><input id="asset-back-on" name="on" type="date" required value="{{ old('on', $today->toDateString()) }}"></div>
                            <div class="field">
                                <label for="asset-back-condition">Condition</label>
                                <select id="asset-back-condition" name="condition" data-no-search>
                                    @foreach (HrAsset::CONDITIONS as $key => $label)
                                        <option value="{{ $key }}" @selected(old('condition', 'good') === $key)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="field"><label for="asset-back-note">Note</label><input id="asset-back-note" name="note" maxlength="300" value="{{ old('note') }}"></div>
                        </div>
                        <button type="submit" class="primary">Record it returned</button>
                    </form>
                </details>
            @endif
            @if ($open->status !== HrAsset::WRITTEN_OFF)
                <details class="hr-action">
                    <summary>Record it lost or written off</summary>
                    <form method="POST" action="{{ route('hr.organisation.assets.write-off', $open) }}">
                        @csrf
                        <div class="fields">
                            <div class="field">
                                <label for="asset-off-outcome">What happened</label>
                                <select id="asset-off-outcome" name="outcome" data-no-search>
                                    @foreach ([HrAsset::LOST, HrAsset::WRITTEN_OFF] as $outcome)
                                        @continue($open->status === $outcome)
                                        <option value="{{ $outcome }}">{{ HrAsset::STATUSES[$outcome] }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="field"><label for="asset-off-on">On</label><input id="asset-off-on" name="on" type="date" required value="{{ $today->toDateString() }}"></div>
                            <div class="field"><label for="asset-off-reason">Reason</label><input id="asset-off-reason" name="reason" maxlength="300" required></div>
                        </div>
                        <button type="submit">Record</button>
                    </form>
                </details>
            @endif
            <details class="hr-action">
                <summary>Change its details</summary>
                <form method="POST" action="{{ route('hr.organisation.assets.update', $open) }}">
                    @csrf @method('PUT')
                    @include('hr.organisation.partials.asset-fields', ['asset' => $open, 'key' => 'a'.$open->id])
                    <button type="submit" class="primary">Save</button>
                </form>
            </details>

            <h3>History</h3>
            <div class="scroll">
                <table>
                    <thead><tr><th>On</th><th>What</th><th>Person</th><th>Condition</th><th>Note</th><th>Recorded by</th></tr></thead>
                    <tbody>
                        @foreach ($history as $event)
                            <tr>
                                <td>{{ $event->happened_on->format('j M Y') }}</td>
                                <td>{{ HrAssetEvent::EVENTS[$event->event] ?? $event->event }}</td>
                                <td>{{ $event->user?->name ?? '—' }}</td>
                                <td>{{ $event->condition ? (HrAsset::CONDITIONS[$event->condition] ?? $event->condition) : '—' }}</td>
                                <td>{{ $event->note ?? '—' }}</td>
                                <td>{{ $event->actor?->name ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <div class="card" id="assets">
        <h2>Assets ({{ $assets->total() }})</h2>
        <form method="GET" action="{{ route('hr.organisation.assets.index') }}#assets" class="hr-org-tools">
            <div class="fields">
                <div class="field"><label for="asset-q">Tag, serial, description or holder</label><input id="asset-q" name="q" type="search" maxlength="80" value="{{ $search }}"></div>
                <div class="field">
                    <label for="asset-show">Show</label>
                    <select id="asset-show" name="show" data-no-search>
                        <option value="">All</option>
                        @foreach (AssetController::FILTERS as $key => $label)
                            <option value="{{ $key }}" @selected($filter === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="asset-company">Company</label>
                    <select id="asset-company" name="company" data-no-search>
                        <option value="">All</option>
                        @foreach ($companies as $company)
                            <option value="{{ $company->id }}" @selected($companyId === $company->id)>{{ $company->name }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <button type="submit">Find</button>
        </form>
        @if ($assets->isEmpty())
            <p class="muted">No assets to show.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Kind</th><th>Tag</th><th>Description</th><th>Company</th><th>Status</th><th>Held by</th><th>Since</th><th class="hr-num">Value</th></tr></thead>
                    <tbody>
                        @foreach ($assets as $asset)
                            @php $leaving = $asset->holder !== null && (! $asset->holder->is_active || $asset->holder->employeeProfile?->left_on !== null); @endphp
                            <tr>
                                <td>{{ $asset->kind }}</td>
                                <td><a href="{{ route('hr.organisation.assets.index', ['asset' => $asset->id]) }}#asset">{{ $asset->tag }}</a></td>
                                <td>{{ $asset->description ?? '—' }}</td>
                                <td>{{ $asset->company?->name }}</td>
                                <td><span class="pill {{ $pill[$asset->status] ?? 'pill-gray' }}">{{ $asset->statusLabel() }}</span></td>
                                <td>{{ $asset->holder?->name ?? '—' }}@if ($leaving) <span class="pill pill-amber">Leaver</span>@endif</td>
                                <td>{{ $asset->issued_on?->format('j M Y') ?? '—' }}</td>
                                <td class="hr-num">{{ $money($asset) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $assets->links() }}
        @endif

        @if ($companies->isNotEmpty())
            <details class="hr-action" id="add" @if ($assets->isEmpty() && $search === '' && $filter === null) open @endif>
                <summary>Add an asset</summary>
                <form method="POST" action="{{ route('hr.organisation.assets.store') }}">
                    @csrf
                    <div class="fields">
                        <div class="field">
                            <label for="asset-new-company">Company or branch</label>
                            <select id="asset-new-company" name="company_id" required>
                                <option value="">Choose…</option>
                                @foreach ($companies as $company)
                                    <option value="{{ $company->id }}" @selected((int) old('company_id') === $company->id)>{{ $company->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="asset-new-condition">Condition</label>
                            <select id="asset-new-condition" name="condition" data-no-search>
                                @foreach (HrAsset::CONDITIONS as $key => $label)
                                    <option value="{{ $key }}" @selected(old('condition', 'new') === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    @include('hr.organisation.partials.asset-fields', ['asset' => null, 'key' => 'new'])
                    <button type="submit" class="primary">Add to stock</button>
                </form>
            </details>
        @endif
    </div>

    @if ($managesGroup)
        <div class="card" id="kinds">
            <h2>Kinds of asset</h2>
            <form method="POST" action="{{ route('hr.organisation.assets.kinds') }}">
                @csrf @method('PUT')
                <div class="field">
                    <label for="asset-kinds">One per line</label>
                    <textarea id="asset-kinds" name="kinds" rows="6" maxlength="2000" class="hrc-input">{{ old('kinds', implode("\n", $kinds)) }}</textarea>
                </div>
                <button type="submit" class="primary">Save kinds</button>
            </form>
            <p class="meta">The whole group uses these. Assets already recorded keep their kind.</p>
        </div>
    @endif
</x-layouts.app>
