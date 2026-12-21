{{-- Leave paid out instead of taken: shown to HR who work with someone's pay. Recorded by one person, approved by
     another; amounts are shown only here, to HR with access to pay. --}}
@php
    use App\Models\HrLeaveEncashment;
@endphp
@if ($payCompanies->isNotEmpty())
    <div class="card" id="encashments">
        <h2>Leave paid out</h2>
        <p class="muted">For kinds of leave marked "can be paid out". Record the days for a person; someone else in HR approves. On approval the days come off the person's balance and are paid as a one-off line of the company's next pay run, at the monthly basic ÷ 30 a day unless the company sets another number below. A final settlement still pays out only what is left.</p>

        <details class="hr-action" @if ($errors->any() || old('person')) open @endif>
            <summary>Record leave paid out</summary>
            <form method="POST" action="{{ route('hr.leave-encashments.store') }}">
                @csrf
                <div class="fields">
                    <div class="field"><label for="enc-person">Employee number or email</label><input id="enc-person" name="person" maxlength="120" value="{{ old('person') }}" required></div>
                    <div class="field"><label for="enc-type">Kind of leave (key)</label><input id="enc-type" name="leave_type" maxlength="20" value="{{ old('leave_type', 'annual') }}" required></div>
                    <div class="field"><label for="enc-days">Days</label><input id="enc-days" type="number" name="days" min="0.5" max="365" step="0.5" value="{{ old('days') }}" required></div>
                    <div class="field"><label for="enc-year">Leave year</label><input id="enc-year" type="number" name="year" min="2020" max="2100" value="{{ old('year', $today->year) }}" required></div>
                    <div class="field"><label for="enc-note">Note (optional)</label><input id="enc-note" name="note" maxlength="200" value="{{ old('note') }}"></div>
                </div>
                <button type="submit" class="primary">Record</button>
            </form>
        </details>

        @if ($encashments->isEmpty())
            <p class="muted">No leave has been paid out yet.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Person</th><th>Leave</th><th>Days</th><th>Amount</th><th>Recorded by</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($encashments as $encashment)
                            <tr>
                                <td>{{ $encashment->user?->name }}</td>
                                <td>{{ $encashment->leave_type }} {{ $encashment->year }}</td>
                                <td>{{ rtrim(rtrim((string) $encashment->days, '0'), '.') }}</td>
                                <td>{{ $encashment->currency }} {{ number_format((float) $encashment->amount, 2) }} <span class="meta">({{ number_format((float) $encashment->daily_rate, 2) }} a day, basic ÷ {{ $encashment->divisor }})</span></td>
                                <td>{{ $encashment->creator?->name }}</td>
                                <td>
                                    @if ($encashment->status === HrLeaveEncashment::PENDING && $encashment->created_by !== auth()->id())
                                        <form method="POST" action="{{ route('hr.leave-encashments.decide', $encashment) }}" class="row">
                                            @csrf @method('PUT')
                                            <button type="submit" name="decision" value="approve" class="primary">Approve</button>
                                            <button type="submit" name="decision" value="decline">Decline</button>
                                        </form>
                                    @else
                                        <span class="pill {{ $encashment->status === HrLeaveEncashment::APPROVED ? 'pill-green' : ($encashment->status === HrLeaveEncashment::PENDING ? 'pill-amber' : 'pill-gray') }}">{{ HrLeaveEncashment::STATUSES[$encashment->status] ?? $encashment->status }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <h3>Daily rate by company</h3>
        <div class="scroll">
            <table>
                <thead><tr><th>Company</th><th>Monthly basic divided by</th></tr></thead>
                <tbody>
                    @foreach ($payCompanies as $company)
                        <tr>
                            <td>{{ $company->name }}</td>
                            <td>
                                <form method="POST" action="{{ route('hr.leave-encashments.divisor', $company) }}" class="row">
                                    @csrf @method('PUT')
                                    <input type="number" name="divisor" min="20" max="31" value="{{ $encashmentRules->divisorFor($company->id) }}" aria-label="Days for {{ $company->name }}">
                                    <button type="submit">Save</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif
