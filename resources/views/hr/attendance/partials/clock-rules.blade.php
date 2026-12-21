{{-- HR's part: clock-in from the phone per company (on or off, the site's place and radius, from anywhere), the
     people who may clock in from anywhere, overtime rates by kind of day, and the day's phone punches. --}}
@php
    use App\Hr\Attendance\OvertimeRates;
@endphp
<div class="card" id="clock-rules">
    <h2>Clock-in from the phone and overtime rates</h2>
    <p class="muted">Clock-in is off until you turn it on for a company. A branch without its own line follows its company. A punch counts only inside the circle around the site, unless "from anywhere" is ticked. Give the site's place as latitude and longitude (from a map app) and the radius in metres.</p>
    <div class="scroll">
        <table>
            <thead><tr><th>Company</th><th>Clock-in</th><th>Overtime rates (× hourly basic)</th></tr></thead>
            <tbody>
                @foreach ($hourCompanies as $company)
                    @php $site = $clockSites->get($company->id); $rates = $ratesByCompany[$company->id] ?? null; @endphp
                    <tr>
                        <td>{{ $company->name }}</td>
                        <td>
                            <form method="POST" action="{{ route('hr.attendance.clock-sites.update', $company) }}">
                                @csrf @method('PUT')
                                <label><input type="checkbox" name="enabled" value="1" @checked($site?->enabled)> On</label>
                                <label><input type="checkbox" name="anywhere" value="1" @checked($site?->anywhere)> From anywhere</label>
                                <div class="fields">
                                    <div class="field"><label for="lat-{{ $company->id }}">Latitude</label><input id="lat-{{ $company->id }}" type="number" step="0.000001" min="-90" max="90" name="latitude" value="{{ $site?->latitude }}"></div>
                                    <div class="field"><label for="lng-{{ $company->id }}">Longitude</label><input id="lng-{{ $company->id }}" type="number" step="0.000001" min="-180" max="180" name="longitude" value="{{ $site?->longitude }}"></div>
                                    <div class="field"><label for="radius-{{ $company->id }}">Radius (m)</label><input id="radius-{{ $company->id }}" type="number" min="20" max="5000" name="radius_m" value="{{ $site?->radius_m ?? 150 }}" required></div>
                                </div>
                                <button type="submit">Save clock-in</button>
                            </form>
                        </td>
                        <td>
                            <form method="POST" action="{{ route('hr.attendance.overtime-rates', $company) }}">
                                @csrf @method('PUT')
                                <div class="fields">
                                    @foreach (OvertimeRates::BANDS as $band => $info)
                                        <div class="field"><label for="rate-{{ $band }}-{{ $company->id }}">{{ $info['label'] }}</label><input id="rate-{{ $band }}-{{ $company->id }}" type="number" step="0.05" min="1" max="5" name="rates[{{ $band }}]" value="{{ $rates[$band] ?? $info['default'] }}"></div>
                                    @endforeach
                                </div>
                                <p class="meta">{{ $rates === null ? 'Not set: all overtime is paid at the one rate of the overtime pay component.' : 'Set: each kind of day is paid at its own rate.' }}</p>
                                <button type="submit">Save rates</button>
                                @if ($rates !== null)<button type="submit" name="clear" value="1">Pay at one rate</button>@endif
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <h3>People who may clock in from anywhere</h3>
    @if ($anywherePeople->isEmpty())
        <p class="muted">Nobody on their own. Field staff can be allowed one by one.</p>
    @else
        <ul>
            @foreach ($anywherePeople as $person)
                <li>
                    {{ $person->name }}
                    <form method="POST" action="{{ route('hr.attendance.clock-anywhere', $person) }}" class="row">
                        @csrf @method('PUT')
                        <input type="hidden" name="anywhere" value="0">
                        <button type="submit">Take back</button>
                    </form>
                </li>
            @endforeach
        </ul>
    @endif
    @if (($gridPeople ?? collect())->isNotEmpty())
        <details class="hr-action">
            <summary>Allow someone on this page</summary>
            <ul>
                @foreach ($gridPeople as $person)
                    @continue($person->employeeProfile?->clock_anywhere)
                    <li>
                        <form method="POST" action="{{ route('hr.attendance.clock-anywhere', $person) }}" class="row">
                            @csrf @method('PUT')
                            <input type="hidden" name="anywhere" value="1">
                            {{ $person->name }} <button type="submit">Allow from anywhere</button>
                        </form>
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
</div>

<div class="card" id="phone-punches">
    <h2>Phone clock-ins on {{ $date->format('l j M Y') }}</h2>
    <p class="meta">Where a punch was made is shown only to HR who look after the person, and to the person.</p>
    @if ($phonePunches->isEmpty())
        <p class="muted">No phone clock-ins that day.</p>
    @else
        <div class="scroll">
            <table>
                <thead><tr><th>Person</th><th>Time</th><th>In or out</th><th>Place</th><th>Accuracy</th></tr></thead>
                <tbody>
                    @foreach ($phonePunches as $punch)
                        <tr>
                            <td>{{ $punch->user?->name }}</td>
                            <td>{{ substr($punch->local_time, 0, 5) }}</td>
                            <td>{{ $punch->direction === 'in' ? 'In' : 'Out' }}</td>
                            <td>
                                @if ($punch->latitude !== null)
                                    {{ $punch->latitude }}, {{ $punch->longitude }}
                                    · {{ $punch->inside ? 'inside the boundary' : 'outside, allowed from anywhere' }}{{ $punch->distance_m !== null ? ', '.$punch->distance_m.' m from the site' : '' }}
                                @else
                                    No place given (allowed from anywhere)
                                @endif
                            </td>
                            <td>{{ $punch->accuracy_m !== null ? '± '.$punch->accuracy_m.' m' : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
