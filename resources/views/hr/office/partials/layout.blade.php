{{-- The Live office page's Office layout tab: the floor plan with who sits where (App\Team\OfficeFloor).
     hr-office-layout.js draws the plan from the JSON below, saves each change as it is made and asks for the plan again
     every few seconds (OfficeController), so everyone with the tab open sees the same office. The Live office passes
     its own address, edit right and TV label for one site (officeLayoutUrl, officeLayoutCanEdit, officeLayoutTvLabel). --}}
@if ($teamOfficeLayout ?? null)
    @php($canEditOffice = (bool) ($officeLayoutCanEdit ?? false))
    <link rel="stylesheet" href="{{ asset('assets/css/hr-office-layout.css') }}?v={{ filemtime(public_path('assets/css/hr-office-layout.css')) }}">
    <div class="office-layout" id="office-layout"
         data-can-edit="{{ $canEditOffice ? '1' : '0' }}"
         data-mode="{{ $canEditOffice ? 'seat' : 'view' }}"
         data-csrf="{{ csrf_token() }}"
         data-url="{{ $officeLayoutUrl }}"
         @isset($officeLayoutTvLabel) data-tv-label="{{ $officeLayoutTvLabel }}" @endisset>
        <header class="ol-top">
            <div>
                <h2 class="ol-title">Office layout</h2>
                <p class="ol-lede" id="ol-summary"></p>
            </div>
            <p class="ol-status" id="ol-status" role="status" aria-live="polite"></p>
        </header>

        <div class="ol-toolbar">
            @if ($canEditOffice)
                <div class="ol-modes" role="group" aria-label="What dragging does">
                    <button type="button" data-ol-mode="seat" aria-pressed="true">Seat people</button>
                    <button type="button" data-ol-mode="arrange" aria-pressed="false">Arrange layout</button>
                </div>
            @endif
            <div class="ol-find">
                <label for="ol-find">Find a person</label>
                <input type="search" id="ol-find" autocomplete="off" placeholder="Name" list="ol-people-list">
            </div>
            <div class="ol-zoom" role="group" aria-label="Zoom">
                <button type="button" id="ol-zoom-out" aria-label="Zoom out"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 8h10"/></svg></button>
                <output id="ol-zoom-value" aria-live="off">100%</output>
                <button type="button" id="ol-zoom-in" aria-label="Zoom in"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 8h10M8 3v10"/></svg></button>
                <button type="button" id="ol-zoom-fit">Fit</button>
            </div>
            @if ($canEditOffice)
                <button type="button" class="ol-btn" id="ol-undo" disabled>Undo</button>
            @endif
        </div>

        <div class="ol-body">
            <div class="ol-floor-wrap">
                <div class="ol-floor" id="ol-floor" tabindex="0" role="group" aria-label="Office floor plan">
                    <div class="ol-sizer" id="ol-sizer">
                        <div class="ol-stage" id="ol-stage"></div>
                    </div>
                </div>
                <div class="ol-legend" id="ol-legend" role="group" aria-label="Show one department"></div>
            </div>

            <aside class="ol-side" aria-label="{{ $canEditOffice ? 'People and the selected item' : 'The selected seat' }}">
                <section class="ol-inspector" id="ol-inspector" aria-live="polite"></section>
                @if ($canEditOffice)
                    <section class="ol-palette" id="ol-palette" hidden>
                        <h3>Add to the plan</h3>
                        <div class="ol-palette-grid">
                            <button type="button" data-ol-add="seat"><i class="ol-pi seat"></i>Seat</button>
                            <button type="button" data-ol-add="pod"><i class="ol-pi pod"></i>Four desks</button>
                            <button type="button" data-ol-add="room"><i class="ol-pi room"></i>Room</button>
                            <button type="button" data-ol-add="fixture"><i class="ol-pi fixture"></i>Furniture</button>
                        </div>
                        <p class="ol-hint">Drag to move. Shift-click or drag across the floor to pick several. Arrow keys nudge, R turns a seat, Delete removes.</p>
                    </section>
                    <section class="ol-roster" id="ol-roster">
                        <h3 id="ol-roster-title">Not seated</h3>
                        <div class="ol-roster-list" id="ol-roster-list"></div>
                    </section>
                @endif
            </aside>
        </div>

        <datalist id="ol-people-list"></datalist>
        <datalist id="ol-departments-list"></datalist>
        <script type="application/json" id="ol-data">@json($teamOfficeLayout)</script>
    </div>
    <script defer src="{{ asset('assets/js/hr-office-layout.js') }}?v={{ filemtime(public_path('assets/js/hr-office-layout.js')) }}"></script>
@endif
