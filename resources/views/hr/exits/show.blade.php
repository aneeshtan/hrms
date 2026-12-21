@php
    use App\Hr\Exits\ExitRules;
    use App\Hr\Exits\Settlements;
    use App\Models\HrSeparation;

    $profile = $person->employeeProfile;
    $currency = $settlement?->currency ?? strtoupper((string) ($company?->currency ?: 'USD'));
    $money = fn (float|string|null $amount): string => $currency.' '.number_format((float) $amount, 2);
    $number = fn (float|int|string|null $value): string => $value === null ? '' : rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    $calculated = array_values(array_filter($lines, fn (array $line): bool => $line['key'] !== 'other'));
    $others = array_values(array_filter($lines, fn (array $line): bool => $line['key'] === 'other'));
@endphp
<x-layouts.app :title="$separation->kindLabel().' of '.$person->name">
    @include('hr.partials.nav')
    <p><a href="{{ route('hr.exits.index') }}#open">← Resignation &amp; exit</a></p>
    <h1>{{ $separation->kindLabel() }} of {{ $person->name }} <span class="pill {{ $separation->statusPill() }}">{{ $separation->statusLabel() }}</span></h1>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    <div class="card" id="details">
        <h2>Details</h2>
        <div class="scroll">
            <table>
                <tbody>
                    <tr><th scope="row">Person</th><td>{{ $person->name }}@if ($profile?->employee_no) · {{ $profile->employee_no }}@endif @if ($company) · {{ $company->name }} ({{ $company->country }})@endif</td></tr>
                    <tr><th scope="row">Manager</th><td>{{ $person->reportsTo?->name ?? 'None' }}</td></tr>
                    <tr><th scope="row">Joined</th><td>{{ $profile?->joined_on?->format('j M Y') ?? 'Not on file' }}</td></tr>
                    <tr><th scope="row">{{ $separation->isResignation() ? 'Submitted' : 'Prepared' }}</th><td>{{ $separation->submitted_on->format('j M Y') }}{{ $separation->isResignation() ? '' : ' by '.($separation->creator?->name ?? 'HR') }}</td></tr>
                    <tr><th scope="row">Reason</th><td>{{ $separation->reasonLabel() }}@if ($separation->reason)<div style="white-space:pre-line">{{ $separation->reason }}</div>@endif</td></tr>
                    <tr><th scope="row">Notice period</th><td>{{ $separation->notice_months }} {{ $separation->notice_months === 1 ? 'month' : 'months' }}, so the earliest last day is {{ $separation->earliest_last_day?->format('j M Y') }}</td></tr>
                    @if ($separation->isResignation())
                        <tr><th scope="row">Last day asked for</th><td>{{ $separation->requested_last_day?->format('j M Y') ?? '—' }}@if ($separation->requested_last_day && $separation->earliest_last_day && $separation->requested_last_day->lessThan($separation->earliest_last_day)) <span class="pill pill-amber">Before the end of the notice period</span>@endif</td></tr>
                        <tr><th scope="row">Manager</th><td>@if ($separation->acknowledged_at) Acknowledged by {{ $separation->acknowledger?->name ?? 'the manager' }} on {{ $separation->acknowledged_at->timezone(app(\App\Branding\Branding::class)->timezone())->format('j M Y') }}@if ($separation->manager_comment): {{ $separation->manager_comment }}@endif @else Not acknowledged yet @endif</td></tr>
                    @else
                        <tr><th scope="row">Written evidence</th><td><div style="white-space:pre-line">{{ $separation->evidence_note }}</div>
                            @foreach ($separation->evidence as $file)
                                <div><a href="{{ route('documents.view', $file) }}" target="_blank" rel="noopener">{{ $file->original_name ?? 'Evidence file '.$loop->iteration }}</a></div>
                            @endforeach
                            @if ($separation->evidence->isEmpty()) <span class="pill pill-red">No file</span> @endif
                        </td></tr>
                    @endif
                    <tr><th scope="row">Last working day</th><td>{{ $separation->last_working_day?->format('j M Y') ?? 'Not agreed yet' }}
                        @if ($separation->notice_change) · {{ HrSeparation::NOTICE_CHANGES[$separation->notice_change] ?? $separation->notice_change }}: {{ $separation->notice_change_reason }}@endif
                        @if ($separation->notice_pay_days !== 0) · {{ abs($separation->notice_pay_days) }} {{ abs($separation->notice_pay_days) === 1 ? 'day' : 'days' }} of notice {{ $separation->notice_pay_days > 0 ? 'paid to the person' : 'not served, deducted' }}@endif
                    </td></tr>
                    @if ($separation->decided_at)
                        <tr><th scope="row">{{ $separation->isResignation() ? 'Accepted' : 'Approved' }} by</th><td>{{ $separation->decider?->name ?? 'HR' }} on {{ $separation->decided_at->timezone(app(\App\Branding\Branding::class)->timezone())->format('j M Y') }}</td></tr>
                    @endif
                    @if ($separation->closed_at)
                        <tr><th scope="row">{{ $separation->statusLabel() }}</th><td>By {{ $separation->closer?->name ?? 'HR' }} on {{ $separation->closed_at->timezone(app(\App\Branding\Branding::class)->timezone())->format('j M Y') }}@if ($separation->close_reason): {{ $separation->close_reason }}@endif</td></tr>
                    @endif
                </tbody>
            </table>
        </div>
    </div>

    @if ($separation->isResignation() && $separation->isPending())
        <div class="card" id="decide">
            <h2>Accept the resignation</h2>
            @if ($separation->status === HrSeparation::SUBMITTED)
                <p class="muted">{{ $person->reportsTo?->is_active ? $person->reportsTo->name.' has not acknowledged it yet. You can acknowledge it in their place.' : $person->name.' has no manager, so you can accept it straight away or acknowledge it first.' }}</p>
                <form method="POST" action="{{ route('hr.exits.acknowledge', $separation) }}" class="row" style="gap:6px;flex-wrap:wrap;margin-bottom:12px">
                    @csrf
                    <input name="comment" maxlength="500" placeholder="Comment (optional)" aria-label="Comment">
                    <button type="submit">Acknowledge in the manager's place</button>
                </form>
            @endif
            <form method="POST" action="{{ route('hr.exits.accept', $separation) }}" data-confirm="Accept the resignation? The last working day goes on the employee file, the exit checklist starts and {{ $person->name }} is told.">
                @csrf
                @method('PUT')
                <div class="fields">
                    <div class="field"><label for="accept-last-day">Agreed last working day</label><input id="accept-last-day" type="date" name="last_working_day" required value="{{ old('last_working_day', ($separation->requested_last_day ?? $separation->earliest_last_day)?->toDateString()) }}"></div>
                    <div class="field">
                        <label for="accept-change">If it is before {{ $separation->earliest_last_day?->format('j M Y') }}, the notice is</label>
                        <select id="accept-change" name="notice_change">
                            <option value="">Served in full</option>
                            @foreach (HrSeparation::NOTICE_CHANGES as $value => $label)
                                <option value="{{ $value }}" @selected(old('notice_change') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field"><label for="accept-change-reason">Why it is waived or shortened</label><input id="accept-change-reason" name="notice_change_reason" maxlength="300" value="{{ old('notice_change_reason') }}"></div>
                    <div class="field"><label for="accept-notice-days">Notice pay bought out, in days (optional)</label><input id="accept-notice-days" type="number" name="notice_pay_days" min="0" max="366" value="{{ old('notice_pay_days') }}"></div>
                    <div class="field">
                        <label for="accept-notice-direction">Those days are</label>
                        <select id="accept-notice-direction" name="notice_pay_direction">
                            <option value="deduct" @selected(old('notice_pay_direction', 'deduct') === 'deduct')>Deducted: notice the person does not serve</option>
                            <option value="pay" @selected(old('notice_pay_direction') === 'pay')>Paid to the person in place of notice</option>
                        </select>
                    </div>
                </div>
                <button type="submit" class="primary">Accept resignation</button>
            </form>
        </div>
    @endif

    @if (! $separation->isResignation() && $separation->status === HrSeparation::PREPARING)
        <div class="card" id="decide">
            <h2>Approval by a second person</h2>
            <p class="muted">{{ $person->name }} is not told by the system and does not see this. Tell them yourself.</p>
            @if ($canApprove)
                <form method="POST" action="{{ route('hr.exits.approve', $separation) }}" data-confirm="Approve this {{ lcfirst($separation->kindLabel()) }}? The last working day goes on {{ $person->name }}'s employee file.">
                    @csrf
                    @method('PUT')
                    <p>Read the reason and open the evidence above before you approve.</p>
                    <button type="submit" class="primary">Approve</button>
                </form>
            @else
                <p>Waiting for a second person in HR, or an administrator. The person who prepared it, the person concerned and their own manager cannot approve it.</p>
            @endif
            <form method="POST" action="{{ route('hr.exits.evidence', $separation) }}" enctype="multipart/form-data" class="row" style="gap:6px;flex-wrap:wrap;margin-top:12px">
                @csrf
                <label for="more-evidence">Add an evidence file</label>
                <input id="more-evidence" type="file" name="evidence" required accept=".pdf,.jpg,.jpeg,.png">
                <button type="submit">Add file</button>
            </form>
        </div>
    @endif

    @if ($separation->isAccepted())
        <div class="card" id="checklist">
            <h2>Exit checklist</h2>
            @if ($hasChecklist)
                <p>{{ $person->name }} has an exit checklist. <a href="{{ route('hr.index') }}#tasks">Open it on HR Centre</a>.</p>
            @else
                <p class="muted">Starting it gives the manager and anyone named in the template their steps in the bell.@if (! $separation->isResignation()) Tell {{ $person->name }} first.@endif</p>
            @endif
            <form method="POST" action="{{ route('hr.exits.checklist', $separation) }}">
                @csrf
                <button type="submit">{{ $hasChecklist ? 'Add any missing visa cancellation steps' : 'Start the exit checklist' }}</button>
            </form>
        </div>

        @include('hr.assets.partials.exit')

        <div class="card" id="settlement">
            <h2>Final settlement @if ($settlement)<span class="pill {{ $settlement->isFinal() ? 'pill-green' : 'pill-amber' }}">{{ $settlement->isFinal() ? 'Finalised' : 'Draft' }}</span>@endif</h2>
            <p class="muted"><strong>Estimate.</strong> {{ Settlements::ESTIMATE }}</p>
            @if (! $seesPay)
                <p class="muted">The settlement shows pay, and your HR access does not include pay for {{ $person->name }}. HR whose access includes pay works it out and finalises it.</p>
            @elseif ($settlement === null)
                @if ($missing !== [])
                    <ul class="errors" role="alert">@foreach ($missing as $problem)<li>{{ $problem }}</li>@endforeach</ul>
                @else
                    <p>The calculator uses the pay in force on the last working day, the service since the joining date, the unused annual leave and the rules for {{ $ruleCountry === ExitRules::DEFAULT_COUNTRY ? 'other countries' : $ruleCountry }}.</p>
                    <form method="POST" action="{{ route('hr.exits.settlement.calculate', $separation) }}">
                        @csrf
                        <button type="submit" class="primary">Calculate the settlement</button>
                    </form>
                @endif
            @else
                <p>
                    Service {{ $settlement->joined_on->format('j M Y') }} to {{ $settlement->left_on->format('j M Y') }}: {{ $number($settlement->service_years) }} years.
                    Monthly pay: basic {{ $money($settlement->basic) }}, gross {{ $money($settlement->gross) }}.
                    Rules: {{ $settlement->country === ExitRules::DEFAULT_COUNTRY ? 'other countries' : $settlement->country }}.
                </p>
                @if ($settlement->isFinal())
                    <div class="scroll">
                        <table>
                            <thead><tr><th>Line</th><th>Working</th><th>Estimated amount ({{ $currency }})</th></tr></thead>
                            <tbody>
                                @foreach ($lines as $line)
                                    <tr><td>{{ $line['label'] }}</td><td>{{ $line['working'] }}</td><td>{{ number_format((float) $line['amount'], 2) }}</td></tr>
                                @endforeach
                                <tr><th scope="row" colspan="2">Earnings</th><td>{{ number_format((float) $settlement->total_earnings, 2) }}</td></tr>
                                <tr><th scope="row" colspan="2">Deductions</th><td>{{ number_format((float) $settlement->total_deductions, 2) }}</td></tr>
                                <tr><th scope="row" colspan="2">Estimated net settlement</th><td><strong>{{ $money($settlement->net) }}</strong></td></tr>
                            </tbody>
                        </table>
                    </div>
                    <p class="muted">Reference {{ $settlement->reference }}. Prepared by {{ $settlement->preparer?->name ?? 'HR' }}, finalised by {{ $settlement->finaliser?->name ?? 'HR' }} on {{ $settlement->finalised_at?->timezone(app(\App\Branding\Branding::class)->timezone())->format('j M Y') }}. It is locked.</p>
                    <p><a href="{{ route('hr.exits.settlement.download', $separation) }}">Download the statement (PDF)</a></p>
                @else
                    <form method="POST" action="{{ route('hr.exits.settlement.update', $separation) }}">
                        @csrf
                        @method('PUT')
                        <div class="scroll">
                            <table>
                                <thead><tr><th>Line</th><th>Working</th><th>Days</th><th>Rate a day</th><th>Estimated amount ({{ $currency }})</th></tr></thead>
                                <tbody>
                                    @foreach ($calculated as $line)
                                        <tr>
                                            <td>{{ $line['label'] }}</td>
                                            <td>{{ $line['working'] }}</td>
                                            <td>@if ($line['rate'] !== null)<input type="number" step="0.01" min="0" name="lines[{{ $line['key'] }}][days]" value="{{ $number($line['days']) }}" aria-label="Days of {{ lcfirst($line['label']) }}" style="width:90px">@endif</td>
                                            <td>{{ $line['rate'] === null ? '' : number_format((float) $line['rate'], 2) }}</td>
                                            <td><x-hr.money-input name="lines[{{ $line['key'] }}][amount]" :value="$line['amount']" :currency="$currency" negative aria-label="Amount of {{ lcfirst($line['label']) }}" /></td>
                                        </tr>
                                    @endforeach
                                    @foreach (array_merge($others, array_fill(0, 3, ['label' => '', 'amount' => null])) as $index => $line)
                                        <tr>
                                            <td><input name="others[{{ $index }}][label]" maxlength="120" value="{{ $line['label'] }}" placeholder="Advance, asset not returned, air ticket…" aria-label="Other line"></td>
                                            <td colspan="3">
                                                <select name="others[{{ $index }}][direction]" aria-label="Earning or deduction">
                                                    <option value="add" @selected(($line['amount'] ?? 0) >= 0)>Earning (+)</option>
                                                    <option value="deduct" @selected(($line['amount'] ?? 0) < 0)>Deduction (−)</option>
                                                </select>
                                            </td>
                                            <td><x-hr.money-input name="others[{{ $index }}][amount]" :value="$line['amount'] === null ? null : abs((float) $line['amount'])" :currency="$currency" aria-label="Amount" /></td>
                                        </tr>
                                    @endforeach
                                    <tr><th scope="row" colspan="4">Earnings</th><td>{{ number_format((float) $settlement->total_earnings, 2) }}</td></tr>
                                    <tr><th scope="row" colspan="4">Deductions</th><td>{{ number_format((float) $settlement->total_deductions, 2) }}</td></tr>
                                    <tr><th scope="row" colspan="4">Estimated net settlement</th><td><strong>{{ $money($settlement->net) }}</strong></td></tr>
                                </tbody>
                            </table>
                        </div>
                        <p class="muted">Change the days of a line and its amount is worked out again at the line's rate; or type the amount itself. Empty an other line's label to remove it. Last changed by {{ $settlement->preparer?->name ?? 'HR' }}.</p>
                        <button type="submit" class="primary">Save draft</button>
                    </form>
                    <div class="row" style="gap:8px;flex-wrap:wrap;margin-top:10px">
                        <form method="POST" action="{{ route('hr.exits.settlement.calculate', $separation) }}" data-confirm="Calculate again from what is on file? Corrections to the calculated lines are replaced; other lines are kept.">
                            @csrf
                            <button type="submit">Calculate again</button>
                        </form>
                        @if ($canFinalise)
                            <form method="POST" action="{{ route('hr.exits.settlement.finalise', $separation) }}" data-confirm="Finalise this settlement? It is locked afterwards and cannot be changed.">
                                @csrf
                                <button type="submit" class="primary">Finalise and lock</button>
                            </form>
                        @endif
                    </div>
                    @unless ($canFinalise)
                        <p class="muted">A second person in HR, or an administrator, finalises it: not the person who prepared or last changed it.</p>
                    @endunless
                @endif
            @endif
        </div>
    @endif

    @if ($separation->isOpen())
        <div class="card" id="interview">
            <h2>Exit interview</h2>
            @if ($separation->interview_on)
                <p>Held on {{ $separation->interview_on->format('j M Y') }} by {{ $separation->interviewer?->name ?? 'someone no longer on staff' }}. Rehire: <span class="pill {{ $separation->rehire_eligible ? 'pill-green' : 'pill-red' }}">{{ $separation->rehire_eligible ? 'Eligible' : 'Not eligible' }}</span></p>
            @endif
            <details class="hr-action" @if (! $separation->interview_on || old('interview_summary')) open @endif>
                <summary>{{ $separation->interview_on ? 'Read or correct the record' : 'Record the interview' }}</summary>
                <form method="POST" action="{{ route('hr.exits.interview', $separation) }}" style="margin-top:10px">
                    @csrf
                    @method('PUT')
                    <div class="fields">
                        <div class="field"><label for="interview-on">Interview date</label><input id="interview-on" type="date" name="interview_on" required value="{{ old('interview_on', $separation->interview_on?->toDateString() ?? $today->toDateString()) }}"></div>
                        <div class="field">
                            <label for="interviewer">Interviewer</label>
                            <select id="interviewer" name="interviewer_id" required>
                                @foreach ($staff as $member)
                                    @continue($member->id === $person->id)
                                    <option value="{{ $member->id }}" @selected((int) old('interviewer_id', $separation->interviewer_id ?? auth()->id()) === $member->id)>{{ $member->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="rehire">Could we hire them again?</label>
                            <select id="rehire" name="rehire_eligible" required>
                                <option value="1" @selected((string) old('rehire_eligible', $separation->rehire_eligible === false ? '0' : '1') === '1')>Yes, eligible for rehire</option>
                                <option value="0" @selected((string) old('rehire_eligible', $separation->rehire_eligible === false ? '0' : '1') === '0')>No, not eligible</option>
                            </select>
                        </div>
                    </div>
                    <div class="field">
                        <label for="interview-summary">Summary</label>
                        <textarea id="interview-summary" name="interview_summary" rows="5" maxlength="5000" required class="hrc-input" style="width:100%" placeholder="Why they are leaving in their own words, what we could have done differently, anything to follow up.">{{ old('interview_summary', $separation->interview_summary) }}</textarea>
                    </div>
                    <button type="submit" class="primary">Save interview</button>
                </form>
            </details>
        </div>

        <div class="card" id="cancel">
            <h2>Cancel</h2>
            <details class="hr-action">
                <summary>Cancel this {{ lcfirst($separation->kindLabel()) }}</summary>
                <form method="POST" action="{{ route('hr.exits.cancel', $separation) }}" style="margin-top:10px"
                      data-confirm="Cancel it?{{ $separation->isAccepted() ? ' The last working day comes off the employee file.' : '' }}{{ $separation->isResignation() ? ' '.$person->name.' is told.' : '' }}">
                    @csrf
                    <div class="field"><label for="cancel-reason">Why</label><input id="cancel-reason" name="reason" maxlength="300" required></div>
                    <button type="submit">Cancel it</button>
                </form>
                @if ($separation->isAccepted()) <p class="muted">The exit checklist stays on HR Centre: remove its steps there if they are no longer needed.</p> @endif
            </details>
        </div>
    @endif
</x-layouts.app>
