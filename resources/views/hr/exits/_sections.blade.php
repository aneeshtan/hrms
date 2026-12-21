{{-- The Resignation & exit tab of HR requests: a person's own resignation, their team's, and HR's exits and exit settings. --}}
@php
    use App\Hr\Exits\ExitRules;
    use App\Hr\Exits\Settlements;
    use App\Models\HrSeparation;

    $months = fn (int $count): string => $count.' '.($count === 1 ? 'month' : 'months');
@endphp
    <div class="card" id="my-resignation">
        <h2>My resignation</h2>
        @if ($openResignation === null)
            <p>Your notice period is <strong>{{ $months($notice['months']) }}</strong>. If you resign today, the earliest last working day is <strong>{{ $notice['earliest']->format('j M Y') }}</strong>.</p>
            <details class="hr-action" @if ($errors->any() || old('reason_category')) open @endif>
                <summary>Submit a resignation</summary>
                <form method="POST" action="{{ route('hr.exits.store') }}" data-confirm="Submit your resignation? Your manager and HR are told straight away." style="margin-top:10px">
                    @csrf
                    <div class="fields">
                        <div class="field">
                            <label for="resign-reason">Main reason</label>
                            <select id="resign-reason" name="reason_category" required>
                                <option value="">Choose…</option>
                                @foreach (HrSeparation::REASONS as $value => $label)
                                    <option value="{{ $value }}" @selected(old('reason_category') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="resign-last-day">Last working day you ask for</label>
                            <input id="resign-last-day" type="date" name="requested_last_day" required min="{{ $today->toDateString() }}" value="{{ old('requested_last_day', $notice['earliest']->toDateString()) }}">
                        </div>
                    </div>
                    <div class="field">
                        <label for="resign-note">Anything you want to add (optional)</label>
                        <textarea id="resign-note" name="note" rows="3" maxlength="2000" class="hrc-input" style="width:100%">{{ old('note') }}</textarea>
                    </div>
                    <p class="muted">A day earlier than {{ $notice['earliest']->format('j M Y') }} needs HR to shorten or waive your notice. You can withdraw the resignation until HR accepts it.</p>
                    <button type="submit" class="primary">Submit resignation</button>
                </form>
            </details>
        @endif
        @if ($mine->isNotEmpty())
            <div class="scroll" style="margin-top:10px">
                <table>
                    <thead><tr><th>Submitted</th><th>Reason</th><th>Last day asked for</th><th>Notice</th><th>Status</th><th>Last working day</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($mine as $item)
                            <tr>
                                <td>{{ $item->submitted_on->format('j M Y') }}</td>
                                <td>{{ $item->reasonLabel() }}</td>
                                <td>{{ $item->requested_last_day?->format('j M Y') ?? '—' }}</td>
                                <td>{{ $months($item->notice_months) }}, to {{ $item->earliest_last_day?->format('j M Y') }}</td>
                                <td>
                                    <span class="pill {{ $item->statusPill() }}">{{ $item->status === HrSeparation::SUBMITTED ? 'Waiting for your manager' : $item->statusLabel() }}</span>
                                    @if ($item->acknowledged_at) <div class="muted">Acknowledged by {{ $item->acknowledger?->name ?? 'your manager' }}</div>@endif
                                    @if ($item->status === HrSeparation::CANCELLED && $item->close_reason) <div class="muted">{{ $item->close_reason }}</div>@endif
                                </td>
                                <td>{{ $item->isAccepted() ? $item->last_working_day?->format('j M Y') : '—' }}</td>
                                <td>
                                    @if ($item->isPending())
                                        <form method="POST" action="{{ route('hr.exits.withdraw', $item) }}" data-confirm="Withdraw your resignation?">
                                            @csrf
                                            <button type="submit">Withdraw</button>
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

    @if ($team->isNotEmpty())
        <div class="card" id="team">
            <h2>My team's resignations ({{ $team->count() }})</h2>
            <div class="scroll">
                <table>
                    <thead><tr><th>Person</th><th>Submitted</th><th>Reason</th><th>Last day asked for</th><th>Earliest by notice</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($team as $item)
                            <tr>
                                <td>{{ $item->user?->name }}</td>
                                <td>{{ $item->submitted_on->format('j M Y') }}</td>
                                <td>{{ $item->reasonLabel() }}@if ($item->reason)<div class="muted">{{ $item->reason }}</div>@endif</td>
                                <td>{{ $item->requested_last_day?->format('j M Y') ?? '—' }}</td>
                                <td>{{ $item->earliest_last_day?->format('j M Y') }}</td>
                                <td>
                                    @if ($item->status === HrSeparation::SUBMITTED)
                                        <form method="POST" action="{{ route('hr.exits.acknowledge', $item) }}" class="row" style="gap:6px;flex-wrap:wrap">
                                            @csrf
                                            <input name="comment" maxlength="500" placeholder="Comment for HR (optional)" aria-label="Comment for HR">
                                            <button type="submit" class="primary">Acknowledge</button>
                                        </form>
                                    @else
                                        <span class="pill {{ $item->statusPill() }}">{{ $item->statusLabel() }}</span>
                                        @if ($item->isAccepted()) <div class="muted">Last working day {{ $item->last_working_day?->format('j M Y') }}</div>@endif
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if ($managesHr)
        <div class="card" id="open">
            <h2>Exits in progress ({{ $open->total() }})</h2>
            @if ($open->isEmpty())
                <p class="muted">Nobody is leaving at the moment.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Person</th><th>How</th><th>Started</th><th>Status</th><th>Last working day</th><th>Exit interview</th><th>Settlement</th></tr></thead>
                        <tbody>
                            @foreach ($open as $item)
                                <tr>
                                    <td><a href="{{ route('hr.exits.show', $item) }}">{{ $item->user?->name }}</a></td>
                                    <td>{{ $item->kindLabel() }}</td>
                                    <td>{{ $item->submitted_on->format('j M Y') }}</td>
                                    <td><span class="pill {{ $item->statusPill() }}">{{ $item->statusLabel() }}</span></td>
                                    <td>{{ $item->last_working_day?->format('j M Y') ?? 'Asked for '.($item->requested_last_day?->format('j M Y') ?? '—') }}</td>
                                    <td>{{ $item->interview_on?->format('j M Y') ?? 'Not held' }}</td>
                                    <td>{{ $item->settlement === null ? 'Not started' : ($item->settlement->isFinal() ? 'Finalised' : 'Draft') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @include('hr.rewards.partials.pager', ['rows' => $open])
                </div>
            @endif
            @if ($closed->isNotEmpty())
                <details style="margin-top:10px">
                    <summary>Withdrawn and cancelled ({{ $closed->count() }})</summary>
                    <div class="scroll">
                        <table>
                            <thead><tr><th>Person</th><th>How</th><th>Started</th><th>Status</th><th>Why</th></tr></thead>
                            <tbody>
                                @foreach ($closed as $item)
                                    <tr>
                                        <td><a href="{{ route('hr.exits.show', $item) }}">{{ $item->user?->name }}</a></td>
                                        <td>{{ $item->kindLabel() }}</td>
                                        <td>{{ $item->submitted_on->format('j M Y') }}</td>
                                        <td><span class="pill {{ $item->statusPill() }}">{{ $item->statusLabel() }}</span></td>
                                        <td>{{ $item->close_reason ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            @endif
        </div>

        <div class="card" id="terminate">
            <h2>Start a termination or other exit</h2>
            <p class="muted">For an exit the person did not ask for: termination, end of contract, probation not passed, redundancy, death in service or retirement. It needs written evidence and a second person in HR, or an administrator, to approve it. The system does not tell the person and does not show it to them: tell them yourself.</p>
            @php $termMember = (int) old('member', request()->integer('member')); $termKind = old('kind', request()->query('kind')); @endphp
            <details class="hr-action" @if ($termMember) open @endif>
                <summary>Prepare one</summary>
                <form method="POST" action="{{ route('hr.exits.terminate') }}" enctype="multipart/form-data" style="margin-top:10px">
                    @csrf
                    <div class="fields">
                        <div class="field">
                            <label for="term-member">Person</label>
                            <select id="term-member" name="member" required>
                                <option value="">Choose…</option>
                                @foreach ($staff as $member)
                                    <option value="{{ $member->id }}" @selected($termMember === $member->id)>{{ $member->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="term-kind">How the employment ends</label>
                            <select id="term-kind" name="kind" required>
                                @foreach (HrSeparation::KINDS as $value => $label)
                                    @continue($value === HrSeparation::RESIGNATION || $value === HrSeparation::TRANSFER)
                                    <option value="{{ $value }}" @selected($termKind === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="term-last-day">Last working day</label>
                            <input id="term-last-day" type="date" name="last_working_day" required value="{{ old('last_working_day') }}">
                        </div>
                        <div class="field">
                            <label for="term-notice-days">Notice pay, in days (optional)</label>
                            <input id="term-notice-days" type="number" name="notice_pay_days" min="0" max="366" value="{{ old('notice_pay_days') }}">
                        </div>
                        <div class="field">
                            <label for="term-notice-direction">Those days are</label>
                            <select id="term-notice-direction" name="notice_pay_direction">
                                <option value="pay" @selected(old('notice_pay_direction') !== 'deduct')>Paid to the person in place of notice</option>
                                <option value="deduct" @selected(old('notice_pay_direction') === 'deduct')>Deducted: notice the person did not serve</option>
                            </select>
                        </div>
                    </div>
                    <div class="field">
                        <label for="term-reason">Reason</label>
                        <textarea id="term-reason" name="reason" rows="3" maxlength="3000" required class="hrc-input" style="width:100%">{{ old('reason') }}</textarea>
                    </div>
                    <div class="field">
                        <label for="term-evidence-note">Written evidence: what it is and what it shows</label>
                        <textarea id="term-evidence-note" name="evidence_note" rows="3" maxlength="3000" required class="hrc-input" style="width:100%" placeholder="Warning letters, the contract clause, the review record…">{{ old('evidence_note') }}</textarea>
                    </div>
                    <div class="field">
                        <label for="term-evidence">Evidence files (PDF, JPG or PNG; at least one, up to five)</label>
                        <input id="term-evidence" type="file" name="evidence[]" multiple required accept=".pdf,.jpg,.jpeg,.png">
                    </div>
                    <button type="submit" class="primary">Prepare for approval</button>
                </form>
            </details>
        </div>

        <div class="card" id="reasons">
            <h2>Exit reasons, last 12 months</h2>
            @if ($reasons === [])
                <p class="muted">Nobody has left in the last 12 months.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Reason</th><th>People</th><th>Share</th></tr></thead>
                        <tbody>
                            @foreach ($reasons as $row)
                                <tr><td>{{ $row['reason'] }}</td><td>{{ $row['count'] }}</td><td>{{ $row['share'] }}%</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="muted">Counted by last working day, for exits that were agreed.</p>
            @endif
        </div>

        <div class="card" id="access">
            <h2>Access after the last working day</h2>
            <p>
                <span class="pill {{ $autoDisable ? 'pill-green' : 'pill-gray' }}">{{ $autoDisable ? 'On' : 'Off' }}</span>
                @if ($autoDisable)
                    Each night at 00:30 Dubai time, the account of anyone whose last working day has passed is disabled: they are signed out. HR is told in the bell.
                @else
                    Accounts are disabled by hand on the Staff accounts page. HR gets a warning in the bell when a last working day has passed and the account is still active.
                @endif
            </p>
            @if ($managesGroup)
            <form method="POST" action="{{ route('hr.exits.auto-disable') }}"
                  data-confirm="{{ $autoDisable ? 'Stop disabling accounts automatically?' : 'Disable accounts automatically the day after the last working day?'.($overdueAccounts > 0 ? ' '.$overdueAccounts.' active '.($overdueAccounts === 1 ? 'account has' : 'accounts have').' a last working day in the past and will be disabled tonight.' : '') }}">
                @csrf
                @method('PUT')
                <input type="hidden" name="on" value="{{ $autoDisable ? 0 : 1 }}">
                <button type="submit">{{ $autoDisable ? 'Turn off' : 'Turn on' }}</button>
            </form>
            @endif
            @if ($overdueAccounts > 0)
                <p class="muted">{{ $overdueAccounts }} active {{ $overdueAccounts === 1 ? 'account has' : 'accounts have' }} a last working day in the past. Administrator accounts are never disabled automatically.</p>
            @endif
        </div>

        <div class="card" id="notice-rules">
            <h2>Notice periods set by local law</h2>
            <p class="muted">A person's notice period comes from their grade. Where a country's law sets a different one, enter it here for that company and grade code; it replaces the grade's own.</p>
            @php $overrideRows = old('overrides', array_merge($noticeOverrides, array_fill(0, 3, ['company_id' => '', 'grade' => '', 'months' => '']))); @endphp
            <details @if ($noticeOverrides !== []) open @endif>
                <summary>{{ count($noticeOverrides) }} set</summary>
                @unless ($managesGroup)<p class="meta">Only HR for the whole group changes these.</p>@endunless
                <form method="POST" action="{{ route('hr.exits.notice') }}" style="margin-top:10px">
                    @csrf
                    @method('PUT')
                    <div class="scroll">
                        <table>
                            <thead><tr><th>Company</th><th>Grade code</th><th>Notice in months</th></tr></thead>
                            <tbody>
                                @foreach ($overrideRows as $index => $row)
                                    <tr>
                                        <td>
                                            <select name="overrides[{{ $index }}][company_id]" aria-label="Company">
                                                <option value="">—</option>
                                                @foreach ($companies as $company)
                                                    <option value="{{ $company->id }}" @selected((int) ($row['company_id'] ?? 0) === $company->id)>{{ $company->name }} ({{ $company->country }})</option>
                                                @endforeach
                                            </select>
                                        </td>
                                        <td><input name="overrides[{{ $index }}][grade]" maxlength="20" value="{{ $row['grade'] ?? '' }}" aria-label="Grade code" style="width:90px"></td>
                                        <td><input type="number" name="overrides[{{ $index }}][months]" min="0" max="12" value="{{ $row['months'] ?? '' }}" aria-label="Notice in months" style="width:90px"></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="muted">Empty a row's grade code to remove it.</p>
                    <button type="submit">Save notice periods</button>
                </form>
            </details>
        </div>

        <div class="card" id="rules">
            <h2>Final settlement rules by country</h2>
            <p class="muted">{{ Settlements::ESTIMATE }} The rules below are what the calculator uses for a person, by the country of their company; a country with no rules of its own uses "Other countries". A daily rate is a month's pay × 12 ÷ the days in a year you enter.</p>
            @foreach ($ruleSets + ['' => ExitRules::BLANK] as $country => $rule)
                @php
                    $isNew = $country === '';
                    $tiers = array_slice(array_merge($rule['gratuity_tiers'], array_fill(0, ExitRules::MAX_TIERS, ['up_to_years' => '', 'days_per_year' => ''])), 0, max(3, count($rule['gratuity_tiers']) + 1));
                    $tiers = array_slice($tiers, 0, ExitRules::MAX_TIERS);
                    $prefix = 'rule-'.($isNew ? 'new' : strtolower($country));
                @endphp
                <details>
                    <summary>
                        {{ $isNew ? 'Add a country' : ($country === ExitRules::DEFAULT_COUNTRY ? 'Other countries' : $country) }}
                        @unless ($isNew)
                            <span class="muted">· leave ÷ {{ $rule['leave_divisor'] }} · {{ $rule['gratuity_tiers'] === [] ? 'no gratuity' : collect($rule['gratuity_tiers'])->map(fn ($tier) => (float) $tier['days_per_year'].' days a year'.($tier['up_to_years'] === null ? '' : ' to year '.(float) $tier['up_to_years']))->implode(', then ') }}</span>
                        @endunless
                    </summary>
                    <form method="POST" action="{{ route('hr.exits.rules') }}" style="margin-top:10px">
                        @csrf
                        @method('PUT')
                        @if ($isNew)
                            <div class="field"><label for="{{ $prefix }}-country">Country code (two letters, for example OM)</label><input id="{{ $prefix }}-country" name="country" maxlength="2" required style="width:90px"></div>
                        @else
                            <input type="hidden" name="country" value="{{ $country }}">
                        @endif
                        <div class="fields">
                            <div class="field">
                                <label for="{{ $prefix }}-leave-basis">Unused leave is paid on</label>
                                <select id="{{ $prefix }}-leave-basis" name="leave_basis">
                                    @foreach (ExitRules::BASES as $value => $label)<option value="{{ $value }}" @selected($rule['leave_basis'] === $value)>{{ $label }}</option>@endforeach
                                </select>
                            </div>
                            <div class="field"><label for="{{ $prefix }}-leave-divisor">Days in a year for a day of leave</label><input id="{{ $prefix }}-leave-divisor" type="number" name="leave_divisor" min="1" max="366" required value="{{ $rule['leave_divisor'] }}"></div>
                            <div class="field"><label for="{{ $prefix }}-notice-divisor">Days in a year for a day of notice pay (gross)</label><input id="{{ $prefix }}-notice-divisor" type="number" name="notice_divisor" min="1" max="366" required value="{{ $rule['notice_divisor'] }}"></div>
                        </div>
                        <div class="fields">
                            <div class="field">
                                <label for="{{ $prefix }}-gratuity-basis">Gratuity is paid on</label>
                                <select id="{{ $prefix }}-gratuity-basis" name="gratuity_basis">
                                    @foreach (ExitRules::BASES as $value => $label)<option value="{{ $value }}" @selected($rule['gratuity_basis'] === $value)>{{ $label }}</option>@endforeach
                                </select>
                            </div>
                            <div class="field"><label for="{{ $prefix }}-gratuity-divisor">Days in a year for a day of gratuity</label><input id="{{ $prefix }}-gratuity-divisor" type="number" name="gratuity_divisor" min="1" max="366" required value="{{ $rule['gratuity_divisor'] }}"></div>
                            <div class="field"><label for="{{ $prefix }}-min">No gratuity under this many months of service</label><input id="{{ $prefix }}-min" type="number" name="gratuity_min_months" min="0" max="120" value="{{ $rule['gratuity_min_months'] }}"></div>
                            <div class="field"><label for="{{ $prefix }}-cap">Most it can be, in months of pay (empty for no limit)</label><input id="{{ $prefix }}-cap" type="number" step="0.5" name="gratuity_cap_months" min="0" max="120" value="{{ $rule['gratuity_cap_months'] }}"></div>
                        </div>
                        <div class="scroll">
                            <table>
                                <thead><tr><th>Up to this year of service (empty for all the years after)</th><th>Days of pay for each year</th></tr></thead>
                                <tbody>
                                    @foreach ($tiers as $index => $tier)
                                        <tr>
                                            <td><input type="number" step="0.5" min="0" max="60" name="gratuity_tiers[{{ $index }}][up_to_years]" value="{{ $tier['up_to_years'] }}" aria-label="Up to this year of service"></td>
                                            <td><input type="number" step="0.5" min="0" max="366" name="gratuity_tiers[{{ $index }}][days_per_year]" value="{{ $tier['days_per_year'] }}" aria-label="Days of pay for each year"></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <p class="muted">Part of a year earns its share of the days. Leave every row empty for no gratuity.</p>
                        <input type="hidden" name="resignation_reduces" value="0">
                        <label style="display:flex;gap:6px;align-items:center;margin-bottom:10px"><input type="checkbox" name="resignation_reduces" value="1" @checked($rule['resignation_reduces'])> Resignation reduces gratuity: one third kept under 3 years of service, two thirds under 5 years, all of it after</label>
                        <button type="submit">{{ $isNew ? 'Add country' : 'Save rules' }}</button>
                    </form>
                </details>
            @endforeach
        </div>
    @endif
