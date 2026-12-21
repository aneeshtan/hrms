@php
    use App\Models\HrTravelRequest;

    $dates = fn (HrTravelRequest $trip): string => $trip->starts_on->format('j M Y').' to '.$trip->ends_on->format('j M Y');
    $place = fn (HrTravelRequest $trip): string => $trip->city.', '.$trip->country.($trip->is_international ? ' (abroad)' : '');
@endphp
<x-layouts.app title="Travel & expenses">
    @include('hr.partials.nav')
    <h1>Travel &amp; expenses</h1>
    <p class="muted">Ask for business trips and claim what you spent. Only you, your manager and HR see your trips and claims; a department head sees a trip abroad when it waits for them.</p>
    <div class="hr-quick" role="group" aria-label="Quick actions">
        <a class="hr-button hr-button-primary" href="#ask-trip">Add trip</a>
        <a class="hr-button" href="#other-claims">Claim another expense</a>
    </div>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    @php
        $travelTabs = array_filter([
            'tab-active' => ['In progress', $active->total() ?: null],
            'tab-trip' => ['Add trip', null],
            'tab-claim' => ['Claim expenses', null],
            'tab-history' => ['My trips and claims', null],
            'tab-approve' => $waiting->isNotEmpty() || $claimsWaiting->isNotEmpty() ? ['To approve', ($waiting->count() + $claimsWaiting->count()) ?: null] : null,
            'tab-team' => $team->isNotEmpty() ? ['My team\'s trips', null] : null,
            'tab-desk' => $managesHr ? ['Travel desk', $toBook->count() ?: null] : null,
            'tab-policy' => $managesGroup ? ['Travel policy', null] : null,
        ]);
        $travelStart = old('kind') ? 'tab-claim' : ($errors->any() && old('purpose') ? 'tab-trip' : '');
    @endphp
    <div class="hr-tabs" data-hr-tabs="{{ $travelStart === '' && ! session('hr_error') ? 'first' : '' }}" data-hr-start="{{ $travelStart }}">
        <div class="hr-tablist" aria-label="Travel and expenses sections">
            @foreach ($travelTabs as $tabId => [$tabLabel, $tabCount])
                @if ($tabId === 'tab-approve' || ($tabId === 'tab-desk' && ! isset($travelTabs['tab-approve']) && ! isset($travelTabs['tab-team'])))<span class="hr-tab-divider" aria-hidden="true">Approve</span>@endif
                <a href="#{{ $tabId }}" class="hr-tab" data-tab="{{ $tabId }}">{{ $tabLabel }}@if ($tabCount)<span class="hr-tab-count">{{ $tabCount }}</span>@endif</a>
            @endforeach
        </div>

    <section class="hr-panel" id="tab-active" aria-label="In progress">
    <div class="card" id="in-progress">
        <h2>In progress ({{ $active->total() }})</h2>
        @if ($active->isEmpty())
            <p class="muted">Nothing is in progress. Add a trip, or claim something you paid for yourself.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>What</th><th>When</th><th>Amount</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($active as $item)
                            @if ($item instanceof HrTravelRequest)
                                <tr>
                                    <td><span class="meta">Trip</span><div>{{ $place($item) }}</div><div class="muted">{{ $item->purpose }}</div></td>
                                    <td>{{ $dates($item) }}</td>
                                    <td>@if ($item->advance_requested)Advance {{ $item->advance_currency }} {{ number_format((float) $item->advance_requested, 2) }}@else—@endif</td>
                                    <td><span class="pill {{ $item->statusPill() }}">{{ $item->statusLabel() }}</span></td>
                                    <td><a href="#trip-{{ $item->id }}">See trip</a></td>
                                </tr>
                            @else
                                <tr>
                                    <td><span class="meta">{{ $item->isForTrip() ? 'Trip expenses' : 'Expense' }}</span><div>{{ $item->title }}</div>@if ($item->is_late)<span class="pill pill-amber">Late</span>@endif</td>
                                    <td>{{ $item->created_at->format('j M Y') }}</td>
                                    <td>{{ $claimAmount($item) }}</td>
                                    <td><span class="pill {{ $item->statusPill() }}">{{ $item->status === \App\Models\HrExpenseClaim::APPROVED ? 'Approved, waiting for payment' : $item->statusLabel() }}</span></td>
                                    <td><a href="{{ route('hr.travel.claims.show', $item) }}">{{ $item->status === \App\Models\HrExpenseClaim::DRAFT ? 'Finish and submit' : 'Open' }}</a></td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($active->hasPages())
                <div class="pager">
                    @if ($active->previousPageUrl())<a href="{{ $active->previousPageUrl() }}">← Previous</a>@endif
                    <span class="muted">Page {{ $active->currentPage() }} of {{ $active->lastPage() }}</span>
                    @if ($active->nextPageUrl())<a href="{{ $active->nextPageUrl() }}">Next →</a>@endif
                </div>
            @endif
        @endif
    </div>
    </section>

    <section class="hr-panel" id="tab-trip" aria-label="Add trip">
    <div class="card" id="ask-trip">
        <h2>Add a trip</h2>
        <p class="muted">Ask at least {{ $leadDays }} working days before you leave: from <strong>{{ $earliestNormal->format('j M Y') }}</strong> on. If you must leave sooner, say why it is urgent. Your manager approves the trip and the travel desk books it. A trip abroad, or a class above the policy, also needs your department head.</p>
            <form method="POST" action="{{ route('hr.travel.trips.store') }}">
                @csrf
                <div class="fields">
                    <div class="field">
                        <label for="trip-purpose">Purpose</label>
                        <input id="trip-purpose" name="purpose" required maxlength="300" value="{{ old('purpose') }}">
                    </div>
                    <div class="field">
                        <label for="trip-city">City</label>
                        <input id="trip-city" name="city" required maxlength="80" value="{{ old('city') }}">
                    </div>
                    <div class="field">
                        <label for="trip-country">Country</label>
                        <select id="trip-country" name="country" required>
                            <option value="">Choose a country</option>
                            @foreach ($countries as $code => $name)
                                <option value="{{ $code }}" @selected(old('country') === $code)>{{ $name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="trip-from">From</label>
                        <input id="trip-from" type="date" name="starts_on" required min="{{ $today->addDay()->toDateString() }}" value="{{ old('starts_on') }}">
                    </div>
                    <div class="field">
                        <label for="trip-to">To</label>
                        <input id="trip-to" type="date" name="ends_on" required min="{{ $today->addDay()->toDateString() }}" value="{{ old('ends_on') }}">
                    </div>
                    <div class="field">
                        <label for="trip-class">Travel class</label>
                        <select id="trip-class" name="travel_class" required>
                            @foreach ($classes as $value => $label)
                                <option value="{{ $value }}" @selected(old('travel_class', 'economy') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="trip-hours">Longest flight, hours (optional)</label>
                        <input id="trip-hours" type="number" name="flight_hours" min="0" max="30" step="0.5" value="{{ old('flight_hours') }}">
                    </div>
                    <div class="field">
                        <label for="trip-nights">Hotel nights</label>
                        <input id="trip-nights" type="number" name="hotel_nights" min="0" max="365" value="{{ old('hotel_nights', 0) }}">
                    </div>
                    <div class="field">
                        <label for="trip-advance">Cash advance (optional)</label>
                        <x-hr.money-input id="trip-advance" name="advance_requested" :value="old('advance_requested')" :currency="old('advance_currency', $conversion['local'])" currency-from="#trip-advance-currency" />
                    </div>
                    <div class="field">
                        <label for="trip-advance-currency">Advance currency</label>
                        <select id="trip-advance-currency" name="advance_currency" data-no-search>
                            @foreach (array_keys($conversion['rates']) as $code)
                                <option value="{{ $code }}" @selected(old('advance_currency', $conversion['local']) === $code)>{{ $code }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div class="field">
                    <label for="trip-notes">Notes for the travel desk (optional)</label>
                    <textarea id="trip-notes" name="notes" rows="2" maxlength="1000" class="hrc-input" style="width:100%">{{ old('notes') }}</textarea>
                </div>
                <div class="field">
                    <label for="trip-urgent">Why it is urgent (only when leaving before {{ $earliestNormal->format('j M Y') }})</label>
                    <input id="trip-urgent" name="urgent_reason" maxlength="300" value="{{ old('urgent_reason') }}" style="width:100%">
                </div>
                <div class="row" style="gap:8px">
                    <button type="submit" name="action" value="submit" class="primary">Submit for approval</button>
                    <button type="submit" name="action" value="draft">Save as draft</button>
                </div>
            </form>
    </div>
    </section>

    <section class="hr-panel" id="tab-claim" aria-label="Claim expenses">
    <div class="card" id="trip-claims">
        <h2>Trip expenses</h2>
        <p class="muted">The flight, hotel, meals and transport of a trip you have finished. Claim within {{ $dueDays }} days of coming back; a later claim needs a reason and is flagged. Any cash advance is taken off the total.</p>
        @if ($completedTrips->isEmpty())
            <p class="meta">You can claim here once one of your trips is marked as completed.</p>
        @else
                <form method="POST" action="{{ route('hr.travel.claims.store') }}" enctype="multipart/form-data">
                    @csrf
                    <input type="hidden" name="kind" value="trip">
                    <div class="fields">
                        <div class="field">
                            <label for="claim-trip">Which trip</label>
                            <select id="claim-trip" name="trip" required>
                                @foreach ($completedTrips as $trip)
                                    <option value="{{ $trip->id }}" @selected((int) old('trip') === $trip->id)>{{ $place($trip) }}, {{ $dates($trip) }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    @include('hr.travel._expense-fields', ['key' => 'trip-claim', 'categories' => \App\Models\HrExpenseLine::TRIP_CATEGORIES, 'typed' => old('kind') === 'trip'])
                    <p><button type="submit" class="primary">Save and continue</button> <span class="meta">Next you can add the trip's other costs, then submit it all together.</span></p>
                </form>
        @endif
    </div>

    <div class="card" id="other-claims">
        <h2>Other expenses: medical, education and more</h2>
        <p class="muted">Anything you paid yourself that is not part of a trip: medical, education, training, phone, fuel and more. Claim within {{ $dueDays }} days of the expense; a later claim needs a reason and is flagged.</p>
            <form method="POST" action="{{ route('hr.travel.claims.store') }}" enctype="multipart/form-data">
                @csrf
                <input type="hidden" name="kind" value="other">
                <div class="fields">
                    <div class="field">
                        <label for="claim-title">What it is for</label>
                        <input id="claim-title" name="title" maxlength="160" required placeholder="e.g. school fees, spring term" value="{{ old('kind') === 'other' ? old('title') : '' }}">
                    </div>
                </div>
                @include('hr.travel._expense-fields', ['key' => 'other-claim', 'categories' => \App\Models\HrExpenseLine::OTHER_CATEGORIES, 'typed' => old('kind') === 'other'])
                <p class="meta">Your manager and HR can open the documents you attach.</p>
                <p><button type="submit" class="primary">Save and continue</button> <span class="meta">Next you can add more expenses, then submit it all together.</span></p>
            </form>
        <p class="meta"><a href="{{ route('hr.travel.claim-form') }}">Download a blank claim form</a> to fill in by hand when you cannot use this page.</p>
    </div>

    </section>

    <section class="hr-panel" id="tab-history" aria-label="My trips and claims">
    <div class="card" id="my-trips">
        <h2>My trips</h2>

        @if ($mine->isEmpty())
            <p class="muted">You have no trips yet.</p>
        @else
            <div class="scroll" style="margin-top:10px">
                <table>
                    <thead><tr><th>Trip</th><th>Dates</th><th>Class</th><th>Entitlement</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($mine as $trip)
                            <tr id="trip-{{ $trip->id }}">
                                <td>{{ $place($trip) }}<div class="muted">{{ $trip->purpose }}</div>@if ($trip->is_urgent)<span class="pill pill-amber">Urgent: {{ $trip->urgent_reason }}</span>@endif</td>
                                <td>{{ $dates($trip) }}</td>
                                <td>{{ $trip->classLabel() }}</td>
                                <td>@include('hr.travel._entitlement')</td>
                                <td>
                                    <span class="pill {{ $trip->statusPill() }}">{{ $trip->statusLabel() }}</span>
                                    @if ($trip->status === HrTravelRequest::DECLINED && $trip->decision_note)<div class="muted">{{ $trip->decision_note }}</div>@endif
                                    @if ($trip->flight_reference)<div>Flight: {{ $trip->flight_reference }}</div>@endif
                                    @if ($trip->hotel_reference)<div>Hotel: {{ $trip->hotel_reference }}</div>@endif
                                </td>
                                <td>
                                    @if ($trip->status === HrTravelRequest::DRAFT)
                                        <form method="POST" action="{{ route('hr.travel.trips.submit', $trip) }}" class="row" style="gap:6px">
                                            @csrf
                                            <input name="urgent_reason" maxlength="300" placeholder="Why it is urgent, if leaving soon" aria-label="Why it is urgent">
                                            <button type="submit" class="primary">Submit</button>
                                        </form>
                                    @endif
                                    @if ($trip->status === HrTravelRequest::BOOKED && ! $trip->starts_on->greaterThan($today))
                                        <form method="POST" action="{{ route('hr.travel.trips.complete', $trip) }}">
                                            @csrf
                                            <button type="submit">Mark as completed</button>
                                        </form>
                                    @endif
                                    @if (in_array($trip->status, [...HrTravelRequest::OPEN, HrTravelRequest::BOOKED], true))
                                        <form method="POST" action="{{ route('hr.travel.trips.cancel', $trip) }}" data-confirm="Cancel this trip?">
                                            @csrf
                                            <button type="submit">Cancel</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>


    <div class="card" id="my-claims">
        <h2>My expense claims</h2>
        @if ($tripClaims->isEmpty() && $otherClaims->isEmpty())
            <p class="muted">You have not claimed anything yet.</p>
        @else
            <h3>Trip expenses</h3>
            @if ($tripClaims->isEmpty())<p class="muted">None yet.</p>@endif
            @include('hr.travel._my-claims', ['claims' => $tripClaims])
            <h3>Other expenses</h3>
            @if ($otherClaims->isEmpty())<p class="muted">None yet.</p>@endif
            @include('hr.travel._my-claims', ['claims' => $otherClaims])
        @endif
    </div>
    </section>

    @if ($waiting->isNotEmpty() || $claimsWaiting->isNotEmpty())
    <section class="hr-panel" id="tab-approve" aria-label="To approve">
        <div class="card" id="to-approve">
            <h2>To approve ({{ $waiting->count() + $claimsWaiting->count() }})</h2>
            @if ($waiting->isNotEmpty())
                <div class="scroll">
                    <table>
                        <thead><tr><th>Person</th><th>Trip</th><th>Dates</th><th>Class</th><th>Entitlement</th><th>Step</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($waiting as $trip)
                                <tr>
                                    <td>{{ $trip->user?->name }}</td>
                                    <td>{{ $place($trip) }}<div class="muted">{{ $trip->purpose }}</div>@if ($trip->is_urgent)<span class="pill pill-amber">Asked for late. Urgent: {{ $trip->urgent_reason }}</span>@endif</td>
                                    <td>{{ $dates($trip) }}</td>
                                    <td>{{ $trip->classLabel() }}</td>
                                    <td>@include('hr.travel._entitlement')</td>
                                    <td>
                                        <span class="pill {{ $trip->statusPill() }}">{{ $trip->statusLabel() }}</span>
                                        @if ($trip->managerApprover)<div class="muted">Manager: {{ $trip->managerApprover->name }}</div>@endif
                                    </td>
                                    <td>
                                        <form method="POST" action="{{ route('hr.travel.trips.approve', $trip) }}">
                                            @csrf
                                            @if ($trip->class_above_entitlement)
                                                <label style="display:block"><input type="checkbox" name="confirm_class" value="1"> I approve {{ strtolower($trip->classLabel()) }}, above the policy</label>
                                            @endif
                                            <button type="submit" class="primary">Approve</button>
                                        </form>
                                        <form method="POST" action="{{ route('hr.travel.trips.decline', $trip) }}" class="row" style="gap:6px;margin-top:6px">
                                            @csrf
                                            <input name="note" maxlength="300" placeholder="Why it is declined" aria-label="Why it is declined" required>
                                            <button type="submit">Decline</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            @if ($claimsWaiting->isNotEmpty())
                <h3>Expense claims</h3>
                <div class="scroll">
                    <table>
                        <thead><tr><th>Person</th><th>Kind</th><th>Claim</th><th>Amount</th><th>Submitted</th><th>Status</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($claimsWaiting as $claim)
                                <tr>
                                    <td>{{ $claim->user?->name }}</td>
                                    <td>{{ $claim->isForTrip() ? 'Trip' : 'Other' }}</td>
                                    <td>{{ $claim->title }}@if ($claim->is_late) <span class="pill pill-amber">Late</span>@endif</td>
                                    <td>{{ $claimAmount($claim) }}</td>
                                    <td>{{ $claim->submitted_at?->format('j M Y') }}</td>
                                    <td><span class="pill {{ $claim->statusPill() }}">{{ $claim->statusLabel() }}</span></td>
                                    <td><a href="{{ route('hr.travel.claims.show', $claim) }}">Review</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>

    @endif

    @if ($team->isNotEmpty())
    <section class="hr-panel" id="tab-team" aria-label="My team's trips">
        <div class="card" id="team">
            <h2>My team's trips</h2>
            <div class="scroll">
                <table>
                    <thead><tr><th>Person</th><th>Trip</th><th>Dates</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($team as $trip)
                            <tr>
                                <td>{{ $trip->user?->name }}</td>
                                <td>{{ $place($trip) }}<div class="muted">{{ $trip->purpose }}</div></td>
                                <td>{{ $dates($trip) }}</td>
                                <td><span class="pill {{ $trip->statusPill() }}">{{ $trip->statusLabel() }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    @endif

    @if ($managesHr)
    <section class="hr-panel" id="tab-desk" aria-label="Travel desk">
        <div class="card" id="travel-desk">
            <h2>Travel desk</h2>
            @if ($toBook->isEmpty())
                <p class="muted">No approved trip is waiting to be booked.</p>
            @else
                <h3>To book ({{ $toBook->count() }})</h3>
                <div class="scroll">
                    <table>
                        <thead><tr><th>Person</th><th>Trip</th><th>Dates</th><th>Class</th><th>Entitlement</th><th>Book</th></tr></thead>
                        <tbody>
                            @foreach ($toBook as $trip)
                                <tr>
                                    <td>{{ $trip->user?->name }}</td>
                                    <td>{{ $place($trip) }}<div class="muted">{{ $trip->purpose }}</div>@if ($trip->notes)<div class="muted">{{ $trip->notes }}</div>@endif</td>
                                    <td>{{ $dates($trip) }}<div class="muted">{{ $trip->hotel_nights }} hotel {{ $trip->hotel_nights === 1 ? 'night' : 'nights' }}</div></td>
                                    <td>{{ $trip->classLabel() }}</td>
                                    <td>@include('hr.travel._entitlement')</td>
                                    <td>
                                        <form method="POST" action="{{ route('hr.travel.trips.book', $trip) }}">
                                            @csrf
                                            @method('PUT')
                                            <input name="flight_reference" maxlength="300" placeholder="Flight booking reference" aria-label="Flight booking reference" style="width:100%">
                                            <input name="hotel_reference" maxlength="300" placeholder="Hotel booking reference" aria-label="Hotel booking reference" style="width:100%;margin-top:4px">
                                            <label style="display:block;margin-top:4px">Advance paid ({{ $trip->advance_currency }})
                                                <x-hr.money-input name="advance_paid" :value="$trip->advance_requested" :currency="$trip->advance_currency" />
                                            </label>
                                            <button type="submit" class="primary" style="margin-top:4px">Booked</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <details style="margin-top:10px">
                <summary>All trips ({{ $allTrips->total() }})</summary>
                <div class="scroll">
                    <table>
                        <thead><tr><th>Person</th><th>Trip</th><th>Dates</th><th>Class</th><th>Status</th><th>Bookings</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($allTrips as $trip)
                                <tr>
                                    <td>{{ $trip->user?->name }}</td>
                                    <td>{{ $place($trip) }}@if ($trip->is_urgent) <span class="pill pill-amber">Urgent</span>@endif @if ($trip->class_above_entitlement) <span class="pill pill-red">Class above policy</span>@endif</td>
                                    <td>{{ $dates($trip) }}</td>
                                    <td>{{ $trip->classLabel() }}</td>
                                    <td><span class="pill {{ $trip->statusPill() }}">{{ $trip->statusLabel() }}</span></td>
                                    <td>{{ collect([$trip->flight_reference ? 'Flight: '.$trip->flight_reference : null, $trip->hotel_reference ? 'Hotel: '.$trip->hotel_reference : null])->filter()->implode(' · ') ?: '—' }}</td>
                                    <td>
                                        @if ($trip->status === HrTravelRequest::BOOKED && $trip->user_id !== auth()->id() && ! $trip->starts_on->greaterThan($today))
                                            <form method="POST" action="{{ route('hr.travel.trips.complete', $trip) }}">
                                                @csrf
                                                <button type="submit">Mark as completed</button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @include('hr.performance._pager', ['rows' => $allTrips])
            </details>

            <details style="margin-top:10px">
                <summary>All expense claims ({{ $allClaims->total() }})</summary>
                <div class="scroll">
                    <table>
                        <thead><tr><th>Person</th><th>Kind</th><th>Claim</th><th>Status</th><th>Payment</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($allClaims as $claim)
                                <tr>
                                    <td>{{ $claim->user?->name }}</td>
                                    <td>{{ $claim->isForTrip() ? 'Trip' : 'Other' }}</td>
                                    <td>{{ $claim->title }}@if ($claim->is_late) <span class="pill pill-amber">Late</span>@endif</td>
                                    <td><span class="pill {{ $claim->statusPill() }}">{{ $claim->statusLabel() }}</span></td>
                                    <td>{{ $claim->paymentLabel() ?? '—' }}</td>
                                    <td><a href="{{ route('hr.travel.claims.show', $claim) }}">Open</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @include('hr.performance._pager', ['rows' => $allClaims])
            </details>
        </div>

    </section>

    @if ($managesGroup)
    <section class="hr-panel" id="tab-policy" aria-label="Travel policy">
        <div class="card" id="policy">
            <h2>Travel policy</h2>
            <p class="muted">Amounts are in US dollars. Rows marked <span class="pill pill-amber">Example</span> hold figures that are an example — replace with the travel policy. A zone lists countries by two-letter code; * covers every country no other zone lists. A band lists grade codes, such as A-E or F, G.</p>
            <form method="POST" action="{{ route('hr.travel.policy') }}">
                @csrf
                @method('PUT')
                <h3>Zones</h3>
                <div class="scroll">
                    <table>
                        <thead><tr><th>Zone</th><th>Countries</th><th>Secondment per day ($)</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($zones as $zone)
                                <tr>
                                    <td><input name="zones[{{ $zone->id }}][name]" value="{{ $zone->name }}" maxlength="80" aria-label="Zone name">@if ($zone->is_example) <span class="pill pill-amber">Example</span>@endif</td>
                                    <td><input name="zones[{{ $zone->id }}][countries]" value="{{ $zone->countries }}" maxlength="600" style="width:100%" aria-label="Countries"></td>
                                    <td><x-hr.money-input name="zones[{{ $zone->id }}][secondment_daily_rate]" :value="$zone->secondment_daily_rate" aria-label="Secondment rate per day" /></td>
                                    <td><label><input type="checkbox" name="zones[{{ $zone->id }}][remove]" value="1"> Remove</label></td>
                                </tr>
                            @endforeach
                            <tr>
                                <td><input name="zones[new][name]" maxlength="80" placeholder="New zone" aria-label="New zone name"></td>
                                <td><input name="zones[new][countries]" maxlength="600" style="width:100%" aria-label="New zone countries"></td>
                                <td><x-hr.money-input name="zones[new][secondment_daily_rate]" aria-label="New zone secondment rate" /></td>
                                <td></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <h3>Grade bands and flight class</h3>
                <div class="scroll">
                    <table>
                        <thead><tr><th>Band</th><th>Grades</th><th>Class</th><th>On flights over (hours)</th><th>Class on longer flights</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($bands as $band)
                                <tr>
                                    <td><input name="bands[{{ $band->id }}][name]" value="{{ $band->name }}" maxlength="40" aria-label="Band name">@if ($band->is_example) <span class="pill pill-amber">Example</span>@endif</td>
                                    <td><input name="bands[{{ $band->id }}][grades]" value="{{ $band->grades }}" maxlength="200" aria-label="Grade codes"></td>
                                    <td><select name="bands[{{ $band->id }}][short_flight_class]" aria-label="Class">@foreach ($classes as $value => $label)<option value="{{ $value }}" @selected($band->short_flight_class === $value)>{{ $label }}</option>@endforeach</select></td>
                                    <td><input type="number" name="bands[{{ $band->id }}][long_flight_hours]" value="{{ $band->long_flight_hours }}" min="0" max="30" step="0.5" aria-label="Flight length in hours"></td>
                                    <td><select name="bands[{{ $band->id }}][long_flight_class]" aria-label="Class on longer flights">@foreach ($classes as $value => $label)<option value="{{ $value }}" @selected($band->long_flight_class === $value)>{{ $label }}</option>@endforeach</select></td>
                                    <td><label><input type="checkbox" name="bands[{{ $band->id }}][remove]" value="1"> Remove</label></td>
                                </tr>
                            @endforeach
                            <tr>
                                <td><input name="bands[new][name]" maxlength="40" placeholder="New band" aria-label="New band name"></td>
                                <td><input name="bands[new][grades]" maxlength="200" aria-label="New band grade codes"></td>
                                <td><select name="bands[new][short_flight_class]" aria-label="New band class">@foreach ($classes as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></td>
                                <td><input type="number" name="bands[new][long_flight_hours]" min="0" max="30" step="0.5" aria-label="New band flight length"></td>
                                <td><select name="bands[new][long_flight_class]" aria-label="New band class on longer flights">@foreach ($classes as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></td>
                                <td></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <h3>Per diem and hotel cap per night ($)</h3>
                <div class="scroll">
                    <table>
                        <thead>
                            <tr><th>Zone</th>@foreach ($bands as $band)<th>{{ $band->name }}: per diem</th><th>{{ $band->name }}: hotel</th>@endforeach</tr>
                        </thead>
                        <tbody>
                            @foreach ($zones as $zone)
                                <tr>
                                    <td>{{ $zone->name }}</td>
                                    @foreach ($bands as $band)
                                        @php $cell = $rate($zone, $band); @endphp
                                        <td><x-hr.money-input name="rates[{{ $zone->id }}][{{ $band->id }}][per_diem]" :value="$cell?->per_diem" aria-label="Per diem for {{ $zone->name }}, {{ $band->name }}" />@if ($cell?->is_example) <span class="pill pill-amber">Example</span>@endif</td>
                                        <td><x-hr.money-input name="rates[{{ $zone->id }}][{{ $band->id }}][hotel_cap]" :value="$cell?->hotel_cap" aria-label="Hotel cap for {{ $zone->name }}, {{ $band->name }}" /></td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <h3>Notice</h3>
                <div class="field" style="max-width:340px">
                    <label for="policy-lead-days">Working days of notice before a trip</label>
                    <input id="policy-lead-days" type="number" name="lead_working_days" min="0" max="{{ \App\Hr\Travel\TravelPolicy::MAX_LEAD_DAYS }}" step="1" required value="{{ old('lead_working_days', $leadDays) }}">
                    <p class="muted">A trip asked for with less notice needs an urgent reason and is marked urgent for the approvers. 0 turns the rule off.</p>
                </div>
                <button type="submit" class="primary" style="margin-top:10px">Save the travel policy</button>
            </form>
        </div>
    </section>
    @endif

    @endif
    </div>
</x-layouts.app>
