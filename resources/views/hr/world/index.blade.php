{{-- The world map (App\Http\Controllers\Hr\WorldMapController): where the whole group's people are based, for HR of the
     whole group only. The Earth is drawn by the bundled engine (resources/js/motion/world-lib.js) from the pictures in
     public/assets/world; hr-world.js places the cities, filters the people, draws today's trips and makes the picture
     to download. The first figures are in the page; hr.world.people is read again every minute. --}}
@php
    $world = fn (string $file): string => asset('assets/world/'.$file).'?v='.@filemtime(public_path('assets/world/'.$file));
    $people = collect($snapshot['people']);
    $countries = collect($snapshot['sites'])->pluck('country_name', 'country')->sort();
    $present = fn (string $key, array $labels): array => array_intersect_key($labels, array_flip($people->pluck($key)->filter()->unique()->all()));
    $types = $present('type', $labels['types']);
    $genders = $present('gender', $labels['genders']);
    $nationalities = $people->pluck('nationality')->filter()->unique()->sort()->values();
@endphp
<x-layouts.app title="World map">
    @include('hr.partials.nav')
    @push('styles')
        <link rel="stylesheet" href="{{ asset('assets/css/hr-world.css') }}?v={{ @filemtime(public_path('assets/css/hr-world.css')) }}">
    @endpush

    <div class="hr-head">
        <div>
            <h1>World map</h1>
            <p class="muted">Where the group's people are based, by country and city, with who is on leave or travelling today.</p>
        </div>
        <button type="button" class="primary wm-download" id="wm-download">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4v11"/><path d="m7 11 5 5 5-5"/><path d="M5 20h14"/></svg>
            Download this view
        </button>
    </div>

    <div class="wm" id="world-map"
        data-url="{{ route('hr.world.people') }}"
        data-file-url="{{ route('hr.people.file', ['member' => '__ID__']) }}"
        data-organisation-url="{{ route('hr.organisation.index') }}"
        data-brand="{{ app(\App\Branding\Branding::class)->shortName() }}"
        data-engine="{{ asset('assets/js/vendor/world-globe.min.js') }}?v={{ @filemtime(public_path('assets/js/vendor/world-globe.min.js')) }}"
        data-earth-low="{{ $world('earth-2048.jpg') }}"
        data-earth-high="{{ $world('earth-5400.jpg') }}"
        data-borders="{{ $world('borders.json') }}"
        data-lights="{{ $world('lights.json') }}">

        <form class="wm-filters" id="wm-filters" aria-label="Filter the people on the map">
            <div class="field wm-filter-search">
                <label for="wm-q">Name or job title</label>
                <input id="wm-q" name="q" type="search" autocomplete="off">
            </div>
            <div class="field">
                <label for="wm-country">Country</label>
                <select id="wm-country" name="country" data-no-search>
                    <option value="">All</option>
                    @foreach ($countries as $code => $name)
                        <option value="{{ $code }}">{{ $name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="wm-company">Company or branch</label>
                <select id="wm-company" name="company" data-no-search>
                    <option value="">All</option>
                    @foreach ($snapshot['companies'] as $company)
                        <option value="{{ $company['id'] }}">{{ $company['name'] }}{{ $company['kind'] === 'branch' ? ' (branch)' : '' }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="wm-department">Department</label>
                <select id="wm-department" name="department" data-no-search>
                    <option value="">All</option>
                    @foreach ($snapshot['departments'] as $department)
                        <option value="{{ $department['id'] }}">{{ $department['name'] }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="wm-type">Employment</label>
                <select id="wm-type" name="type" data-no-search>
                    <option value="">All</option>
                    @foreach ($types as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="wm-today">Today</label>
                <select id="wm-today" name="today" data-no-search>
                    <option value="">Everyone</option>
                    @foreach ($labels['today'] as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            @if (count($genders) > 1)
                <div class="field">
                    <label for="wm-gender">Gender</label>
                    <select id="wm-gender" name="gender" data-no-search>
                        <option value="">All</option>
                        @foreach ($genders as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            @if ($nationalities->count() > 1)
                <div class="field">
                    <label for="wm-nationality">Nationality</label>
                    <select id="wm-nationality" name="nationality" data-no-search>
                        <option value="">All</option>
                        @foreach ($nationalities as $nationality)
                            <option value="{{ $nationality }}">{{ $nationality }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            <button type="reset" class="wm-clear" id="wm-clear" hidden>Clear filters</button>
        </form>

        <div class="wm-main" id="wm-main">
            <div class="wm-stage" id="wm-stage">
                <canvas class="wm-canvas" id="wm-canvas" tabindex="0" aria-label="The Earth with the cities where people are based. Drag to turn it, scroll or press plus and minus to zoom, and use the arrow keys to move."></canvas>
                <canvas class="wm-routes" id="wm-routes" aria-hidden="true"></canvas>
                <div class="wm-pins" id="wm-pins"></div>
                <p class="wm-state" id="wm-state" role="status">Loading the Earth…</p>

                <p class="wm-live" id="wm-live"><span class="wm-live-dot" aria-hidden="true"></span><span id="wm-live-word">Live</span><time id="wm-clock"></time></p>

                <div class="wm-switch" role="group" aria-label="Globe or flat map">
                    <button type="button" id="wm-globe" aria-pressed="true">Globe</button>
                    <button type="button" id="wm-flat" aria-pressed="false">Flat map</button>
                </div>

                <div class="wm-zoom" role="group" aria-label="Zoom">
                    <button type="button" id="wm-zoom-in" aria-label="Zoom in" title="Zoom in"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></button>
                    <button type="button" id="wm-zoom-out" aria-label="Zoom out" title="Zoom out"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14"/></svg></button>
                    <button type="button" id="wm-home" aria-label="Show everyone" title="Show everyone"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="6.5"/><path d="M12 2v3.5M12 18.5V22M2 12h3.5M18.5 12H22"/></svg></button>
                </div>

                <ul class="wm-legend" aria-label="What the map shows">
                    <li><span class="wm-key wm-key-pin" aria-hidden="true"></span>People based in a city</li>
                    <li><span class="wm-key wm-key-route" aria-hidden="true"></span>Travelling today</li>
                    <li><span class="wm-key wm-key-night" aria-hidden="true"></span>Night, as it is now</li>
                </ul>

                <div class="wm-play">
                    <button type="button" id="wm-tour" aria-pressed="false">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path class="wm-ico-play" d="M8 5.5v13l10-6.5z"/><path class="wm-ico-stop" d="M7 7h10v10H7z"/></svg>
                        <span id="wm-tour-word">Play tour</span>
                    </button>
                    <button type="button" id="wm-full" aria-pressed="false">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg>
                        <span id="wm-full-word">Full screen</span>
                    </button>
                </div>
            </div>

            <aside class="wm-panel" id="wm-panel" aria-label="People on the map" aria-live="polite"></aside>
        </div>

        <p class="wm-note muted" id="wm-note"></p>
    </div>

    <dialog class="wm-preview" id="wm-preview" aria-labelledby="wm-preview-title">
        <div class="wm-preview-head">
            <h2 id="wm-preview-title">Picture of this view</h2>
            <p class="muted" id="wm-preview-about"></p>
        </div>
        <div class="wm-preview-frame"><img id="wm-preview-image" alt="The map as it will be downloaded, with the filters and figures of this view"></div>
        <div class="wm-preview-actions">
            <a class="wm-preview-save" id="wm-preview-save" download>Download picture</a>
            <button type="button" id="wm-preview-close">Close</button>
        </div>
    </dialog>

    <script type="application/json" id="wm-data">@json(['snapshot' => $snapshot, 'labels' => $labels])</script>
    <script defer src="{{ asset('assets/js/hr-world.js') }}?v={{ @filemtime(public_path('assets/js/hr-world.js')) }}"></script>
</x-layouts.app>
