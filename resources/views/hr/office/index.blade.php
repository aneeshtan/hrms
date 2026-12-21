{{-- Live office (App\Http\Controllers\Hr\OfficeController): one site (a company or branch) at a time.
     Today is the site's floor with what the HR records say about the day, drawn by hr-office-floor.js in its HR mode
     from hr.office.today; Office layout is the site's floor plan, edited with the shared plan editor
     (hr.office.partials.layout) against hr.office.plan.*. Someone who may read only the plan gets that, with no tabs. --}}
<x-layouts.app title="Live office">
    @include('hr.partials.nav')
    @push('styles')
        <link rel="stylesheet" href="{{ asset('assets/css/hr-office-floor.css') }}?v={{ @filemtime(public_path('assets/css/hr-office-floor.css')) }}">
        <link rel="stylesheet" href="{{ asset('assets/css/hr-office.css') }}?v={{ @filemtime(public_path('assets/css/hr-office.css')) }}">
    @endpush

    <div class="hr-head">
        <div>
            <h1>Live office</h1>
            <p class="muted">
                @if ($showsToday)
                    Each site's floor plan, and who is in today from the door scanner, with leave and travel.
                @else
                    Your site's floor plan: who sits where.
                @endif
            </p>
        </div>
    </div>

    @if ($site === null)
        <p class="muted">There is no site to show. Your employee file does not place you in a company or branch yet; HR can add it.</p>
    @else
        @if ($sites->count() > 1)
            <form method="GET" action="{{ route('hr.office.index') }}" class="fields hr-office-picker">
                <div class="field">
                    <label for="office-site">Site</label>
                    <select id="office-site" name="company">
                        @foreach ($sites->groupBy('country') as $country => $countrySites)
                            <optgroup label="{{ $country }}">
                                @foreach ($countrySites as $option)
                                    <option value="{{ $option->id }}" @selected($option->id === $site->id)>{{ $option->name }}{{ $option->kind === 'branch' ? ' (branch)' : '' }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </div>
                <div class="field"><button type="submit">Show</button></div>
            </form>
        @endif

        <section id="view-live-office" class="hr-office" aria-label="{{ $site->name }}">
            @if ($showsToday)
                <nav class="hrc-page-tabs" aria-label="Live office views">
                    <button type="button" class="hrc-page-tab" data-office-tab="live" aria-pressed="{{ $startTab === 'live' ? 'true' : 'false' }}">Today</button>
                    <button type="button" class="hrc-page-tab" data-office-tab="layout" aria-pressed="{{ $startTab === 'layout' ? 'true' : 'false' }}">Office layout</button>
                </nav>

                <div id="office-today" class="hrc-lo is-hr" data-mode="hr" data-url="{{ route('hr.office.today', $site->id) }}" data-brand="{{ app(\App\Branding\Branding::class)->shortName() }}" @if ($startTab === 'layout') hidden @endif>
                    <div class="hrc-lo-day" id="lo-day">
                        <button type="button" id="lo-day-back" aria-label="Previous day">&lsaquo;</button>
                        <strong id="lo-day-label" aria-live="polite"></strong>
                        <button type="button" id="lo-day-next" aria-label="Next day">&rsaquo;</button>
                        <button type="button" id="lo-day-today" class="hrc-lo-day-today" hidden>Back to live</button>
                        <button type="button" id="lo-replay" class="hrc-lo-replay" aria-pressed="false" hidden>&#9654; Replay the day</button>
                        <button type="button" id="lo-follow" class="hrc-lo-replay hrc-lo-tilt" aria-pressed="false" title="Closes in on the selected person and stays with them as they walk.">Follow person</button>
                        <button type="button" id="lo-tilt" class="hrc-lo-replay" aria-pressed="true" title="In the 3D view, drag the office to turn it and double-click to put it back.">Flat plan</button>
                    </div>
                    <div class="hrc-lo-tiles" id="lo-tiles" aria-label="Today at this site"></div>
                    <div class="hrc-lo-main">
                        <div class="hrc-lo-stage-wrap" id="lo-stage-wrap">
                            <div class="hrc-lo-stage" id="lo-stage" role="group" aria-label="Floor plan of {{ $site->name }} with who is in today"></div>
                            <p id="lo-state" class="hrc-lo-state" role="status">Loading the office…</p>
                            <p id="lo-stamp" class="hrc-lo-stamp" hidden></p>
                        </div>
                        <aside class="hrc-lo-panel" id="lo-panel" aria-label="Selected person" aria-live="polite"></aside>
                    </div>
                    <section class="hrc-lo-card hrc-lo-events" id="lo-events" aria-label="Everything on this day" hidden></section>
                    <div class="hrc-lo-cards hr-office-cards">
                        <section class="hrc-lo-card" id="lo-report" aria-label="The day in short"></section>
                    </div>
                    <p class="hrc-lo-note">
                        A person counts as in from their first door scan of the day, in the site's own time (UTC{{ \Carbon\CarbonImmutable::now($zone)->format('P') }}), and as gone from their last.
                        @if ($countsLateness)
                            A late start is a first scan after {{ \Carbon\CarbonImmutable::parse($hours['start'])->addMinutes((int) $hours['grace'])->format('H:i') }}: the site's {{ $hours['start'] }} start with its {{ (int) $hours['grace'] }} minutes' grace.
                        @endif
                        Leave shows once it is approved, and travel for approved or booked trips. Weekends and confirmed public holidays of the site are not working days, so nobody is late or missing on them.
                        People getting up from their desk, typing, lunch in the pantry, the tea round and the evening clean are illustrations to bring the plan to life. They do not say where anyone is: nothing here tracks location, and the door scanner records only coming in and leaving.
                    </p>
                </div>
            @endif

            <div id="office-layout-workspace" @if ($showsToday && $startTab === 'live') hidden @endif>
                @include('hr.office.partials.layout', [
                    'teamOfficeLayout' => $plan,
                    'officeLayoutUrl' => route('hr.office.plan.show', $site->id),
                    'officeLayoutCanEdit' => $canEdit,
                    'officeLayoutTvLabel' => 'TV screen',
                ])
            </div>
        </section>

        @if ($showsToday)
            @push('scripts')
                <script defer src="{{ asset('assets/js/hr-office-sprite.js') }}?v={{ @filemtime(public_path('assets/js/hr-office-sprite.js')) }}"></script>
                <script defer src="{{ asset('assets/js/hr-office-floor.js') }}?v={{ @filemtime(public_path('assets/js/hr-office-floor.js')) }}"></script>
            @endpush
        @endif
    @endif
</x-layouts.app>
