@php
    use App\Hr\Approvals\ApprovalSettings;

    $level = $company ? $company->name : 'the whole group (default)';
    $leaveOwn = $own[ApprovalSettings::LEAVE];
    $leaveSteps = old('steps', $leaveOwn['steps'] ?? ($effective[ApprovalSettings::LEAVE]['steps'] ?? []));
    $tripsShown = $own[ApprovalSettings::TRIPS] ?? $effective[ApprovalSettings::TRIPS];
    $escalationShown = $own[ApprovalSettings::ESCALATION] ?? $effective[ApprovalSettings::ESCALATION];
    $describeSteps = function (?array $leave) use ($names): string {
        if ($leave === null) {
            return 'Standard: the line manager decides, or HR when the person has none. HR may decide any request of the people they look after.';
        }

        return collect($leave['steps'])->map(fn (array $step, int $index): string => ($index + 1).'. '.ApprovalSettings::STEP_TYPES[$step['type']]
            .($step['type'] === ApprovalSettings::PERSON ? ' ('.($names[$step['person_id']] ?? 'someone no longer active').')' : '')
            .($step['over_days'] !== null ? ', for leave of more than '.\App\Hr\LeaveDesk::days((float) $step['over_days']) : ''))->implode('; ').'.';
    };
    $describeEscalation = function (?array $escalation): string {
        if ($escalation === null || ($escalation['remind_after'] === null && $escalation['escalate_after'] === null)) {
            return 'Off.';
        }

        return implode(' ', array_filter([
            $escalation['remind_after'] !== null ? 'Remind the manager after '.$escalation['remind_after'].' working days.' : null,
            $escalation['escalate_after'] !== null ? 'Escalate after '.$escalation['escalate_after'].' working days to '.lcfirst(ApprovalSettings::TARGETS[$escalation['target']]).'.' : null,
        ]));
    };
@endphp
<x-layouts.app title="Approvals">
    @include('hr.partials.nav')
    <header class="hr-head">
        <div>
            <h1>Approvals</h1>
            <p class="muted">Who approves leave, trips and expense claims, reminders and escalations when a request waits too long, and who decides for whom while someone is away. Part of <a href="{{ route('hr.leave-rules.index') }}">Leave rules</a>.</p>
        </div>
    </header>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif
    @if ($errors->any())
        <ul class="errors" role="alert">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    @endif

    <div class="card" id="level">
        <h2>Settings for {{ $level }}</h2>
        <p class="muted">Each company follows the company above it, then the group default, unless it has its own setting. With nothing set anywhere, every request is approved as it always was.</p>
        @if ($companies->isNotEmpty())
            <form method="GET" action="{{ route('hr.leave-rules.approvals') }}" class="row">
                <label for="approvals-company">Show</label>
                <select id="approvals-company" name="company">
                    @if ($managesGroup)<option value="">The whole group (default)</option>@endif
                    @foreach ($companies as $choice)
                        <option value="{{ $choice->id }}" @selected($choice->id === $companyId)>{{ $choice->name }}</option>
                    @endforeach
                </select>
                <button type="submit">Show</button>
            </form>
        @endif
    </div>

    <div class="card" id="leave">
        <h2>Leave approval steps</h2>
        <p>In use: {{ $describeSteps($effective[ApprovalSettings::LEAVE]) }}@if ($company && $leaveOwn === null) <span class="pill pill-gray">Follows {{ $inherited[ApprovalSettings::LEAVE] === null ? 'the standard rule' : 'the level above' }}</span>@endif</p>
        <p class="meta">A request goes through the steps in order. A step for longer leave applies only when the request is for more than that many days. A step with nobody to decide it (no manager's manager, no department head) is left out, and so is one whose approver already decides an earlier step. Nobody decides two steps of the same request. HR who look after the person may still decide any step.</p>
        <form method="POST" action="{{ route('hr.leave-rules.approvals.save', 'leave') }}">
            @csrf @method('PUT')
            <input type="hidden" name="company_id" value="{{ $companyId }}">
            <div class="scroll">
                <table>
                    <thead><tr><th>Step</th><th>Who decides</th><th>Named person</th><th>Only for leave longer than (days)</th></tr></thead>
                    <tbody>
                        @for ($i = 0; $i < ApprovalSettings::MAX_STEPS; $i++)
                            @php $row = $leaveSteps[$i] ?? []; @endphp
                            <tr>
                                <td>{{ $i + 1 }}</td>
                                <td>
                                    <label class="hrc-sr-only" for="step-type-{{ $i }}">Who decides step {{ $i + 1 }}</label>
                                    <select id="step-type-{{ $i }}" name="steps[{{ $i }}][type]">
                                        <option value="">No step</option>
                                        @foreach (ApprovalSettings::STEP_TYPES as $type => $label)
                                            <option value="{{ $type }}" @selected(($row['type'] ?? ($i === 0 && $leaveSteps === [] ? ApprovalSettings::LINE_MANAGER : '')) === $type)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </td>
                                <td>
                                    @include('hr.partials.person-picker', ['name' => 'steps['.$i.'][person_id]', 'id' => 'step-person-'.$i, 'label' => 'Named person for step '.($i + 1), 'labelHidden' => true, 'value' => $row['person_id'] ?? null, 'valueName' => isset($row['person_id']) ? ($names[$row['person_id']] ?? null) : null, 'scope' => 'all'])
                                </td>
                                <td>
                                    <label class="hrc-sr-only" for="step-days-{{ $i }}">Only for leave longer than, step {{ $i + 1 }}</label>
                                    <input id="step-days-{{ $i }}" name="steps[{{ $i }}][over_days]" type="number" min="0" max="365" step="0.5" value="{{ $row['over_days'] ?? '' }}" placeholder="Every request">
                                </td>
                            </tr>
                        @endfor
                    </tbody>
                </table>
            </div>
            <p class="row">
                <button type="submit" class="primary">Save the steps</button>
                <button type="submit" name="inherit" value="1">{{ $company ? 'Follow the level above' : 'Back to the standard rule' }}</button>
            </p>
        </form>
    </div>

    <div class="card" id="trips">
        <h2>Trips and expense claims</h2>
        <p>Trips: the manager approves, then the department head ({{ lcfirst(ApprovalSettings::TRIP_HEAD_MODES[$tripsShown['head'] ?? ApprovalSettings::TRIP_HEAD_DEFAULT]) }}@if (($tripsShown['head'] ?? null) === ApprovalSettings::TRIP_HEAD_OVER) of ${{ number_format((float) $tripsShown['over_usd'], 2) }}@endif), then the travel desk books it. Expense claims: the manager approves, then HR approves for payment; this order is fixed.</p>
        <form method="POST" action="{{ route('hr.leave-rules.approvals.save', 'trips') }}" class="fields">
            @csrf @method('PUT')
            <input type="hidden" name="company_id" value="{{ $companyId }}">
            <div class="field">
                <label for="trip-head">The department head approves a trip</label>
                <select id="trip-head" name="head">
                    @foreach (ApprovalSettings::TRIP_HEAD_MODES as $mode => $label)
                        <option value="{{ $mode }}" @selected(($tripsShown['head'] ?? ApprovalSettings::TRIP_HEAD_DEFAULT) === $mode)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="trip-over">Cash advance above, in US dollars</label>
                <input id="trip-over" name="over_usd" type="number" min="0" step="1" value="{{ $tripsShown['over_usd'] ?? '' }}" placeholder="e.g. 1000">
            </div>
            <p class="row">
                <button type="submit" class="primary">Save</button>
                <button type="submit" name="inherit" value="1">{{ $company ? 'Follow the level above' : 'Back to the standard rule' }}</button>
            </p>
        </form>
    </div>

    <div class="card" id="escalation">
        <h2>Reminders and escalation</h2>
        <p>In use: {{ $describeEscalation($effective[ApprovalSettings::ESCALATION]) }}</p>
        <p class="meta">For leave, trips, expense claims and attendance explanations waiting for the person's manager. Counted in the person's working days, without weekends and confirmed public holidays. After an escalation the item waits for the one it was escalated to as well, who may approve or decline it; the manager still can.</p>
        <form method="POST" action="{{ route('hr.leave-rules.approvals.save', 'escalation') }}" class="fields">
            @csrf @method('PUT')
            <input type="hidden" name="company_id" value="{{ $companyId }}">
            <div class="field">
                <label for="remind-after">Remind the manager after (working days)</label>
                <input id="remind-after" name="remind_after" type="number" min="1" max="60" value="{{ $escalationShown['remind_after'] ?? '' }}" placeholder="Off">
            </div>
            <div class="field">
                <label for="escalate-after">Escalate after (working days)</label>
                <input id="escalate-after" name="escalate_after" type="number" min="1" max="60" value="{{ $escalationShown['escalate_after'] ?? '' }}" placeholder="Off">
            </div>
            <div class="field">
                <label for="escalate-to">Escalate to</label>
                <select id="escalate-to" name="target">
                    @foreach (ApprovalSettings::TARGETS as $target => $label)
                        <option value="{{ $target }}" @selected(($escalationShown['target'] ?? ApprovalSettings::HR) === $target)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <p class="row">
                <button type="submit" class="primary">Save</button>
                <button type="submit" name="inherit" value="1">{{ $company ? 'Follow the level above' : 'Turn off' }}</button>
            </p>
        </form>
    </div>

    <div class="card" id="delegations">
        <h2>Delegations ({{ $delegations->count() }})</h2>
        <p class="muted">Who decides for whom while someone is away, for the people you look after: today's and those coming. A delegate decides what waits for the person as a manager (leave, trips, expense claims, attendance explanations), never HR work, pay or a second approval of money, and never their own request.</p>
        @if ($delegations->isEmpty())
            <p class="muted">Nobody has named a delegate.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Away</th><th>Decides for them</th><th>From</th><th>To</th><th>Named by</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($delegations as $delegation)
                            <tr>
                                <td>{{ $delegation->delegator?->name }}@if ($delegation->note)<br><span class="meta">{{ $delegation->note }}</span>@endif</td>
                                <td>{{ $delegation->delegate?->name }}</td>
                                <td>{{ $delegation->starts_on->format('j M Y') }}</td>
                                <td>{{ $delegation->ends_on->format('j M Y') }} @if ($delegation->isActiveOn($today))<span class="pill pill-blue">Now</span>@endif</td>
                                <td>{{ $delegation->creator?->name ?? '—' }}</td>
                                <td>
                                    <form method="POST" action="{{ route('hr.delegations.end', $delegation) }}" data-confirm="End this delegation now?">
                                        @csrf @method('DELETE')
                                        <input type="hidden" name="from" value="approvals">
                                        <button type="submit">End</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <h3>Name a delegate for someone</h3>
        <form method="POST" action="{{ route('hr.delegations.store') }}" class="fields">
            @csrf
            <input type="hidden" name="from" value="approvals">
            <div class="field">
                @include('hr.partials.person-picker', ['name' => 'delegator_id', 'id' => 'deleg-away', 'label' => 'Who is away', 'scope' => 'managed', 'required' => true])
            </div>
            <div class="field">
                @include('hr.partials.person-picker', ['name' => 'delegate_id', 'id' => 'deleg-to', 'label' => 'Who decides for them', 'scope' => 'all', 'required' => true])
            </div>
            <div class="field">
                <label for="deleg-from">From</label>
                <input id="deleg-from" name="starts_on" type="date" value="{{ old('starts_on', $today->toDateString()) }}" required>
            </div>
            <div class="field">
                <label for="deleg-until">Until</label>
                <input id="deleg-until" name="ends_on" type="date" value="{{ old('ends_on') }}" required>
            </div>
            <div class="field">
                <label for="deleg-note">Note (optional)</label>
                <input id="deleg-note" name="note" maxlength="200" value="{{ old('note') }}" placeholder="e.g. annual leave">
            </div>
            <p><button type="submit" class="primary">Name the delegate</button></p>
        </form>
    </div>
</x-layouts.app>
