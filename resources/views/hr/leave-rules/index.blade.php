@php
    use App\Hr\LeaveDesk;
    use App\Models\HrLeaveType;

    $plain = fn (?float $number): string => $number === null ? '—' : rtrim(rtrim(number_format($number, 1), '0'), '.');
    $limits = function (HrLeaveType $type) use ($plain): string {
        $parts = array_filter([
            $type->gender ? ucfirst($type->gender).' staff only' : null,
            $type->min_service_months ? 'after '.$type->min_service_months.' months of service' : null,
            $type->max_days !== null ? 'at most '.LeaveDesk::days($type->max_days).' a request' : null,
            $type->needs_attachment ? 'document needed'.($type->attachment_over_days > 0 ? ' over '.LeaveDesk::days($type->attachment_over_days) : '') : null,
            $type->half_day_allowed ? null : 'no half days',
            $type->encashable ? 'can be paid out'.($type->encash_max_days !== null ? ', at most '.LeaveDesk::days($type->encash_max_days).' a year' : '') : null,
            $type->needs_balance ? 'uses a balance' : null,
        ]);

        return $parts === [] ? '—' : ucfirst(implode(', ', $parts));
    };
    $addsRules = $managesGroup || $ownCountries->isNotEmpty() || $companies->isNotEmpty();
    $countriesWithoutHolidays = $countries->reject(fn (string $country): bool => ($holidays[$country][$today->year] ?? collect())->contains(fn ($holiday): bool => $holiday->isConfirmed()));
@endphp
<x-layouts.app title="Leave rules">
    @include('hr.partials.nav')
    <h1>Leave rules</h1>
    <p class="muted">The kinds of leave and the public holidays for each country. A person follows the rules of their company, set on <a href="{{ route('hr.organisation.index') }}">Organisation</a>. Someone with no company follows the general rules on <a href="{{ route('hr.index') }}#allowances">HR Centre</a>.</p>
    <p><a href="{{ route('hr.leave-rules.approvals') }}">Approvals</a>: who approves leave, trips and expense claims in each company, reminders and escalation when a request waits too long, and who decides for whom while someone is away.</p>
    @unless ($managesGroup)
        <p class="muted">You see the rules for everyone and those of the countries and companies you look after. You change the rules of a country when you look after all of it, and of a company when you look after it with its branches; the rules for everyone are changed by HR for the whole group.</p>
    @endunless

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    @include('hr.leave-rules._settings')

    <div class="card" id="default-types">
        <h2>Leave everyone can ask for ({{ count($general) }})</h2>
        <p class="muted">These are in HR Centre from the start. The number of annual and sick days is set under <a href="#allowances">Leave allowances</a>.</p>
        <div class="scroll">
            <table>
                <thead><tr><th>Kind of leave</th><th>Days a year</th><th>Pay</th><th>Half days</th><th></th></tr></thead>
                <tbody>
                    @foreach ($general as $rule)
                        @php
                            $row = $types->first(fn (HrLeaveType $type): bool => $type->key === $rule->key && $type->country === null && $type->company_id === null);
                            $days = $rule->allowance ?? $allowances[$rule->key] ?? null;
                        @endphp
                        <tr>
                            <td><strong>{{ $rule->label }}</strong></td>
                            <td>{{ $rule->isCompOff() ? 'Earned by working on a day off' : ($days === null ? 'No set number' : LeaveDesk::days((float) $days)) }}</td>
                            <td>{{ HrLeaveType::PAID[$rule->paid] ?? $rule->paid }}</td>
                            <td>{{ $rule->halfDayAllowed ? 'Yes' : 'No' }}</td>
                            <td>
                                @if ($row && $canChange($row))
                                    <a href="#type-{{ $row->id }}">Change<span class="hrc-sr-only"> {{ $rule->label }}</span></a>
                                @elseif ($addsRules)
                                    <a href="{{ route('hr.leave-rules.index', ['change' => $rule->key]) }}#add-type">{{ $managesGroup ? 'Change' : 'Change where you work' }}<span class="hrc-sr-only"> {{ $rule->label }}</span></a>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <div class="card" id="types">
        <h2>Kinds of leave by country ({{ $types->count() }})</h2>
        <p class="muted">A kind only one country or company has, such as paternity leave, or a default kind with different rules there. Drafts are not offered to anyone.</p>
        @if ($types->isEmpty())
            <p class="muted">Nothing added yet, so everyone has the default kinds above.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Country</th><th>Kind of leave</th><th>Key</th><th>Company</th><th>Counted in</th><th>Days a year</th><th>Pay</th><th>Limits</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($types as $type)
                            <tr>
                                <td>{{ $type->country ?? 'All' }}</td>
                                <td><a href="#type-{{ $type->id }}">{{ $type->label }}</a></td>
                                <td><code>{{ $type->key }}</code></td>
                                <td>{{ $type->company?->name ?? '—' }}</td>
                                <td>{{ HrLeaveType::COUNTING[$type->counting] ?? $type->counting }}</td>
                                <td>{{ $plain($type->allowance_days) }}</td>
                                <td>{{ HrLeaveType::PAID[$type->paid] ?? $type->paid }}</td>
                                <td>{{ $limits($type) }}</td>
                                <td>
                                    <span class="pill {{ $type->isConfirmed() ? 'pill-green' : 'pill-amber' }}">{{ HrLeaveType::STATUSES[$type->status] ?? $type->status }}</span>
                                    @unless ($type->is_active)<span class="pill pill-gray">Not active</span>@endunless
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @foreach ($types as $type)
            @continue(! $canChange($type))
            <details class="hr-action" id="type-{{ $type->id }}">
                <summary>Change {{ $type->label }} ({{ $type->country ?? 'all countries' }})</summary>
                <form method="POST" action="{{ route('hr.leave-rules.types.update', $type) }}">
                    @csrf @method('PUT')
                    @include('hr.leave-rules._type-fields', ['type' => $type, 'key' => 't'.$type->id])
                    <button type="submit" class="primary">Save {{ $type->label }}</button>
                </form>
            </details>
        @endforeach

        @if ($addsRules)
        <details class="hr-action" id="add-type" @if ($changing || old('key')) open @endif>
            <summary>{{ $changing ? 'Change '.$changing->label() : 'Add a kind of leave' }}</summary>
            @if ($changing)
                <p class="muted">Leave the country and company blank to change it for everyone, or choose one to change it only there. <a href="{{ route('hr.leave-rules.index') }}#add-type">Add a new kind instead</a></p>
            @endif
            <form method="POST" action="{{ route('hr.leave-rules.types.store') }}">
                @csrf
                @include('hr.leave-rules._type-fields', ['type' => null, 'key' => 'new', 'start' => $changing ? ($general[$changing->value] ?? null) : null, 'startDays' => $changing ? ($general[$changing->value]->allowance ?? $allowances[$changing->value] ?? null) : null])
                <button type="submit" class="primary">{{ $changing ? 'Save '.$changing->label() : 'Add' }}</button>
            </form>
        </details>
        @endif
    </div>

    @if (app(\App\Hr\HrSections::class)->isOn('comp_off'))
    <div class="card" id="comp-off">
        <h2>Comp-off credit waiting ({{ $compOffWaiting->count() }})</h2>
        <p class="muted">Credit people ask for when they work on a weekend day or a public holiday. Once approved it can be taken as comp-off leave for {{ \App\Hr\LeaveRules\CompOff::EXPIRY_MONTHS }} months from the day worked.</p>
        @include('hr.leave-rules._comp-off-waiting', ['credits' => $compOffWaiting, 'from' => 'rules'])
    </div>
    @endif

    <div class="card" id="carry">
        <h2>Carried-forward leave waiting ({{ $carryWaiting->count() }})</h2>
        @if ($carryWaiting->isEmpty())
            <p class="muted">Nothing is waiting. {{ $rules['carry_needs_approval'] ? 'Carried-forward leave will wait here after the yearly carry forward is run on HR Centre.' : 'Carried-forward leave is added to balances straight away; switch on approval below to decide each one here.' }}</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Person</th><th>Into year</th><th>Days</th><th>Note</th><th>Decision</th></tr></thead>
                    <tbody>
                        @foreach ($carryWaiting as $adjustment)
                            <tr>
                                <td>{{ $adjustment->user->name }}</td>
                                <td>{{ $adjustment->year }}</td>
                                <td>{{ LeaveDesk::days($adjustment->days) }}</td>
                                <td>{{ $adjustment->note ?: '—' }}</td>
                                <td>
                                    @if ($adjustment->user_id === auth()->id())
                                        <span class="meta">Someone else in HR decides your own.</span>
                                    @else
                                        <form method="POST" action="{{ route('hr.leave-carry.decide', $adjustment) }}" class="row">
                                            @csrf @method('PUT')
                                            <button type="submit" name="decision" value="approve" class="primary">Approve</button>
                                            <button type="submit" name="decision" value="decline">Decline</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <form method="POST" action="{{ route('hr.leave-carry.decide-all') }}" class="row" data-confirm="Decide all the carried-forward leave waiting here at once?">
                @csrf @method('PUT')
                <button type="submit" name="decision" value="approve" class="primary">Approve all</button>
                <button type="submit" name="decision" value="decline">Decline all</button>
            </form>
        @endif
    </div>

    <div class="card" id="settings">
        <h2>Leave settings</h2>
        @unless ($managesGroup)
            <p>Leave beyond the balance is {{ $rules['refuse_beyond_balance'] ? 'refused' : 'still sent for a decision' }}, and carried-forward leave {{ $rules['carry_needs_approval'] ? 'waits for HR\'s approval' : 'is added straight away' }}. These settings apply to everyone, so HR for the whole group changes them.</p>
        @else
        <form method="POST" action="{{ route('hr.leave-rules.settings') }}">
            @csrf @method('PUT')
            <p>
                <label><input type="checkbox" name="refuse_beyond_balance" value="1" @checked($rules['refuse_beyond_balance'])> Refuse leave beyond the balance</label><br>
                <span class="meta">Off: a request for more days than the person has left is still sent, and whoever decides it sees the shortfall. On: it is refused when it is made. Applies to kinds of leave that use a balance.</span>
            </p>
            <p>
                <label><input type="checkbox" name="carry_needs_approval" value="1" @checked($rules['carry_needs_approval'])> Carry-forward needs approval</label><br>
                <span class="meta">Off: the yearly carry forward adds unused days to each balance straight away. On: each person's carried days wait on this page until HR approves or declines them.</span>
            </p>
            <button type="submit" class="primary">Save settings</button>
        </form>
        @endunless
    </div>

    <div class="card" id="holidays">
        <h2>Public holidays by country</h2>
        <p class="muted">For people placed in a company, the confirmed holidays of that company's country are left out when leave is counted in working days. Drafts do not count until the year is confirmed. People with no company keep the office calendar on KPIs → Calendar.</p>
        @if ($countriesWithoutHolidays->isNotEmpty())
            <ul class="errors" role="alert"><li>No confirmed {{ $today->year }} holidays for {{ $countriesWithoutHolidays->implode(', ') }}. Until they are entered and confirmed, leave for people in {{ $countriesWithoutHolidays->count() === 1 ? 'that country' : 'those countries' }} is counted with no public holidays taken out.</li></ul>
        @endif

        @forelse ($holidays as $country => $years)
            @foreach ($years as $year => $ofYear)
                @php $drafts = $ofYear->reject(fn ($holiday) => $holiday->isConfirmed())->count(); @endphp
                <details @if ($year >= $today->year) open @endif>
                    <summary>{{ $country }} {{ $year }}: {{ $ofYear->count() }} {{ $ofYear->count() === 1 ? 'holiday' : 'holidays' }}@if ($drafts > 0), {{ $drafts }} still draft @else, confirmed @endif</summary>
                    <div class="scroll">
                        <table>
                            <thead><tr><th>Date</th><th>Day</th><th>Holiday</th><th>Status</th><th></th></tr></thead>
                            <tbody>
                                @foreach ($ofYear as $holiday)
                                    <tr>
                                        <td>{{ $holiday->date->format('j M Y') }}</td>
                                        <td>{{ $holiday->date->format('l') }}</td>
                                        <td>{{ $holiday->name }}</td>
                                        <td><span class="pill {{ $holiday->isConfirmed() ? 'pill-green' : 'pill-amber' }}">{{ $holiday->isConfirmed() ? 'Confirmed' : 'Draft' }}</span></td>
                                        <td>
                                            @if ($ownsCountry($country))
                                                <form method="POST" action="{{ route('hr.leave-rules.holidays.destroy', $holiday) }}" data-confirm="Remove {{ $holiday->name }} on {{ $holiday->date->format('j M Y') }}?">
                                                    @csrf @method('DELETE')
                                                    <button type="submit">Remove</button>
                                                </form>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if ($drafts > 0 && $ownsCountry($country))
                        <form method="POST" action="{{ route('hr.leave-rules.holidays.confirm') }}" data-confirm="Confirm the {{ $year }} holidays for {{ $country }}? They are then left out of working-day counts.">
                            @csrf @method('PUT')
                            <input type="hidden" name="country" value="{{ $country }}">
                            <input type="hidden" name="year" value="{{ $year }}">
                            <button type="submit" class="primary">Confirm {{ $country }} {{ $year }}</button>
                        </form>
                    @endif
                </details>
            @endforeach
        @empty
            <p class="muted">No holidays entered yet.</p>
        @endforelse

        @if ($managesGroup || $ownCountries->isNotEmpty())
        <h3>Enter or paste holidays</h3>
        <form method="POST" action="{{ route('hr.leave-rules.holidays.store') }}">
            @csrf
            <div class="fields">
                <div class="field">
                    <label for="hol-country">Country code</label>
                    <input id="hol-country" name="country" maxlength="2" minlength="2" value="{{ old('country', $managesGroup ? $countries->first() : $ownCountries->first()) }}" placeholder="AE" required style="text-transform:uppercase">
                </div>
                <div class="field">
                    <label for="hol-lines">Holidays, one per line</label>
                    <textarea id="hol-lines" name="holidays" rows="8" class="hrc-input" style="width:100%" placeholder="2027-01-01 New Year's Day&#10;2027-12-02 National Day" required>{{ old('holidays') }}</textarea>
                    <span class="meta">Write each as YYYY-MM-DD and the name. A date already listed takes the new name.</span>
                </div>
            </div>
            <button type="submit" class="primary">Save holidays</button>
        </form>
        @endif
    </div>

    @include('hr.leave-rules._encashments')
</x-layouts.app>
