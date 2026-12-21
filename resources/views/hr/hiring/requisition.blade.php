@php
    use App\Models\EmployeeProfile;
    use App\Models\HrRequisition;

    $money = fn (float|string|null $amount): string => ($requisition->company?->currency ?? 'USD').' '.number_format((float) $amount, 2);
    $salaryPill = ['inside' => 'pill-green', 'below' => 'pill-amber', 'above' => 'pill-red', 'none' => 'pill-gray'];
@endphp
<x-layouts.app :title="'Requisition: '.$requisition->title">
    @include('hr.partials.nav')
    <p><a href="{{ route('hr.hiring.index') }}#requisitions">← Hiring</a></p>
    <h1>{{ $requisition->title }} <span class="pill {{ $requisition->statusPill() }}">{{ $requisition->statusLabel() }}</span></h1>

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
                    <tr><th scope="row">Department</th><td>{{ $requisition->department?->name ?? 'None' }}</td></tr>
                    <tr><th scope="row">Company</th><td>{{ $requisition->company ? $requisition->company->name.' ('.$requisition->company->country.')' : 'None' }}</td></tr>
                    @if ($requisition->position_id)<tr><th scope="row">Position</th><td>{{ $requisition->position?->title ?? 'No longer on record' }}</td></tr>@endif
                    <tr><th scope="row">Grade</th><td>{{ $requisition->grade ? $requisition->grade->code.' · '.$requisition->grade->name : 'None' }}</td></tr>
                    <tr><th scope="row">Reason</th><td>{{ HrRequisition::REASONS[$requisition->reason] ?? $requisition->reason }}@if ($requisition->replaces): {{ $requisition->replaces->name }}@endif</td></tr>
                    <tr><th scope="row">Headcount</th><td>{{ $requisition->headcount }} ({{ $hired }} hired)</td></tr>
                    <tr><th scope="row">Employment type</th><td>{{ EmployeeProfile::EMPLOYMENT_TYPES[$requisition->employment_type] ?? $requisition->employment_type }}</td></tr>
                    <tr><th scope="row">Location</th><td>{{ $requisition->location ?? '—' }}</td></tr>
                    @if ($manages || $requisition->requested_by === auth()->id() || $requisition->manager_approver_id === auth()->id())
                        <tr><th scope="row">Budgeted monthly salary</th><td>{{ $requisition->budget_monthly === null ? 'Not given' : $money($requisition->budget_monthly) }}</td></tr>
                    @endif
                    <tr><th scope="row">Raised by</th><td>{{ $requisition->requester?->name }}</td></tr>
                    <tr><th scope="row">Hiring manager</th><td>{{ $requisition->hiringManager?->name ?? '—' }}</td></tr>
                    @if ($requisition->managerApprover)
                        <tr><th scope="row">Manager's approval</th><td>{{ $requisition->managerApprover->name }}: {{ $requisition->manager_approved_at ? 'approved on '.$requisition->manager_approved_at->format('j M Y') : 'not yet' }}</td></tr>
                    @endif
                    @if ($requisition->decided_at)
                        <tr><th scope="row">Decided</th><td>{{ $requisition->decider?->name ?? 'HR' }} on {{ $requisition->decided_at->format('j M Y') }}@if ($requisition->decision_note): {{ $requisition->decision_note }}@endif</td></tr>
                    @endif
                    <tr><th scope="row">Job description</th><td><div style="white-space:pre-line">{{ $requisition->description ?? '—' }}</div></td></tr>
                </tbody>
            </table>
        </div>
    </div>

    @if ($manages || $canDecide || $requisition->requested_by === auth()->id())
        <div class="card" id="budget">
            <h2>Headcount and budget check</h2>
            <p>Active people in {{ $budget['scope'] }} today: <strong>{{ $budget['active'] }}</strong>. Other approved requisitions there: <strong>{{ $budget['approved'] }}</strong> {{ $budget['approved'] === 1 ? 'person' : 'people' }}. This one asks for <strong>{{ $budget['asked'] }}</strong>.</p>
            <p>Budgeted salary: <span class="pill {{ $salaryPill[$budget['salary']['status']] ?? 'pill-gray' }}">{{ $budget['salary']['text'] }}</span></p>
        </div>
    @endif

    @if ($requisition->status === HrRequisition::DRAFT && ($manages || $requisition->requested_by === auth()->id()))
        <div class="card" id="submit">
            <h2>Send for approval</h2>
            <p class="muted">It goes to {{ $requisition->requester?->name }}'s manager first, when they have one, then to HR.</p>
            <div class="row" style="gap:6px;flex-wrap:wrap">
                <form method="POST" action="{{ route('hr.hiring.requisitions.submit', $requisition) }}">
                    @csrf
                    <button type="submit" class="primary">Send for approval</button>
                </form>
                <form method="POST" action="{{ route('hr.hiring.requisitions.close', $requisition) }}" data-confirm="Cancel this requisition?">
                    @csrf
                    <input type="hidden" name="reason" value="cancelled">
                    <button type="submit">Cancel it</button>
                </form>
            </div>
        </div>
    @endif

    @if ($canDecide)
        <div class="card" id="decide">
            <h2>Approve or decline</h2>
            <form method="POST" action="{{ route('hr.hiring.requisitions.decide', $requisition) }}">
                @csrf
                @method('PUT')
                <div class="field"><label for="decide-note">Note (needed to decline)</label><input id="decide-note" name="note" maxlength="300" value="{{ old('note') }}"></div>
                <div class="row" style="gap:6px">
                    <button type="submit" name="action" value="approve" class="primary">Approve</button>
                    <button type="submit" name="action" value="decline">Decline</button>
                </div>
            </form>
        </div>
    @elseif ($requisition->status === HrRequisition::WAITING)
        <div class="card" id="decide">
            <h2>Approval</h2>
            <p class="muted">{{ $requisition->approval_step === HrRequisition::STEP_MANAGER ? 'Waiting for '.($requisition->managerApprover?->name ?? 'the manager').'.' : 'Waiting for HR.' }} The person who raised it cannot approve it.</p>
        </div>
    @endif

    @if ($requisition->isOpen() && ($manages || $requisition->hiring_manager_id === auth()->id()))
        <div class="card" id="advert">
            <h2>Job advert</h2>
            <p class="muted">Copy this text to a job board yourself. Nothing is posted from here, and pay is never in it.</p>
            <textarea readonly rows="10" class="hrc-input" style="width:100%" aria-label="Job advert text">{{ $advert }}</textarea>
        </div>
    @endif

    @if ($seesCandidates)
        <div class="card" id="candidates">
            <h2>Candidates</h2>
            @if ($applications->isEmpty())
                <p class="muted">No candidates yet.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Name</th><th>Source</th><th>Stage</th>@if ($seesAll)<th>Average score</th>@endif<th></th></tr></thead>
                        <tbody>
                            @foreach ($applications as $application)
                                @php $average = $seesAll ? $pipeline->averageScore($application->interviews) : null; @endphp
                                <tr>
                                    <td>{{ $application->candidate?->name }}</td>
                                    <td>{{ $application->candidate?->sourceLabel() }}@if ($application->candidate?->referrer) · {{ $application->candidate->referrer->name }}@endif</td>
                                    <td><span class="pill {{ $application->stagePill() }}">{{ $application->stageLabel() }}</span></td>
                                    @if ($seesAll)<td>{{ $average === null ? '—' : number_format($average, 2).' / 5' }}</td>@endif
                                    <td><a href="{{ route('hr.hiring.applications.show', $application) }}">Open</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            @if ($manages && $requisition->isOpen() && $candidates->isNotEmpty())
                <form method="POST" action="{{ route('hr.hiring.applications.store', $requisition) }}" class="row" style="gap:6px;flex-wrap:wrap;margin-top:12px">
                    @csrf
                    <label for="add-candidate">Put forward an existing candidate</label>
                    <select id="add-candidate" name="candidate_id" required>
                        @foreach ($candidates as $candidate)
                            <option value="{{ $candidate->id }}">{{ $candidate->name }} · {{ $candidate->email }}</option>
                        @endforeach
                    </select>
                    <button type="submit">Add</button>
                </form>
            @endif
            @if ($manages && $requisition->isOpen())
                <p class="muted"><a href="{{ route('hr.hiring.index') }}#candidates">Add a new candidate</a> on the Hiring page.</p>
            @endif
        </div>
    @endif

    @if ($manages)
        <div class="card" id="criteria">
            <h2>What interviewers rate</h2>
            <form method="POST" action="{{ route('hr.hiring.requisitions.criteria', $requisition) }}">
                @csrf
                @method('PUT')
                <div class="field">
                    <label for="criteria-text">One criterion per line, each rated from 1 to 5</label>
                    <textarea id="criteria-text" name="criteria" rows="5" maxlength="2000" class="hrc-input" style="width:100%">{{ implode("\n", $requisition->criteriaList()) }}</textarea>
                </div>
                <button type="submit">Save criteria</button>
            </form>
        </div>

        @if (in_array($requisition->status, [HrRequisition::APPROVED, HrRequisition::WAITING, HrRequisition::DECLINED], true))
            <div class="card" id="close">
                <h2>Close the requisition</h2>
                <form method="POST" action="{{ route('hr.hiring.requisitions.close', $requisition) }}" class="row" style="gap:6px;flex-wrap:wrap" data-confirm="Close this requisition? No more candidates can be added.">
                    @csrf
                    <select name="reason" aria-label="Why it is closed">
                        @foreach (HrRequisition::CLOSE_REASONS as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    <button type="submit">Close</button>
                </form>
            </div>
        @endif
    @endif
</x-layouts.app>
