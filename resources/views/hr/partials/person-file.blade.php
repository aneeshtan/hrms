{{-- One person's employee file, leave, checklists and documents on HR Centre (/hr?person=…). $row comes from
     HrOverview::personFile; $stagePill, $expiry, $today, $allowances, $policy, $templates from the page. --}}
@php
    use App\Hr\DocumentKind;
    use App\Hr\LeaveDesk;
    use App\Models\EmployeeProfile;

    $person = $row['user'];
    $file = $person->employeeProfile;
    $isLeaving = $file?->exit_type || $file?->left_on || $file?->resigned_on || $file?->exit_reason || $file?->rehire_eligible !== null;
    $organisation = app(\App\Hr\Org\Organisation::class);
@endphp
<section id="person-{{ $person->id }}" class="hr-person" aria-labelledby="person-{{ $person->id }}-name">
    <h2 id="person-{{ $person->id }}-name">{{ $person->name }}: employee file and documents</h2>
    <p>
        <a href="{{ route('hr.people.file', $person) }}">Open full file</a> <span class="meta">Company, grade, pay, bank details and dependants.</span>
        · <a href="{{ route('hr.index') }}#people">Close</a>
    </p>
    @if ($person->id === auth()->id())
        <p class="muted">This is your own file. Ask for a change on <a href="{{ route('hr.people.file', $person) }}#change-requests">My file</a>, and your manager approves it.</p>
    @else
    <form method="POST" action="{{ route('hr.people.update', $person) }}" class="hr-file-form">
        @csrf @method('PUT')
        <fieldset>
            <legend>Employment</legend>
            <div class="fields">
                <div class="field"><label for="f-no-{{ $person->id }}">Employee no.</label><input id="f-no-{{ $person->id }}" name="employee_no" maxlength="20" value="{{ $file?->employee_no }}" autocomplete="off"></div>
                <div class="field"><label for="f-join-{{ $person->id }}">Joined on</label><input id="f-join-{{ $person->id }}" name="joined_on" type="date" value="{{ $row['joined_on']?->toDateString() }}" data-fill-target="#f-prob-{{ $person->id }}" data-fill-months="6" data-fill-note="Filled in as six months after joining; change it if the contract says otherwise."></div>
                <div class="field"><label for="f-prob-{{ $person->id }}">Probation ends on</label><input id="f-prob-{{ $person->id }}" name="probation_ends_on" type="date" value="{{ $file?->probation_ends_on?->toDateString() }}"></div>
                <div class="field">
                    <label for="f-out-{{ $person->id }}">Probation outcome</label>
                    <select id="f-out-{{ $person->id }}" name="probation_outcome">
                        <option value="">Not decided</option>
                        @foreach (EmployeeProfile::PROBATION_OUTCOMES as $value => $label)
                            <option value="{{ $value }}" @selected($file?->probation_outcome === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field"><label for="f-al-{{ $person->id }}">Annual leave days (blank = {{ rtrim(rtrim(number_format($allowances['annual'], 1), '0'), '.') }})</label><input id="f-al-{{ $person->id }}" name="annual_leave_days" type="number" min="0" max="99" step="0.5" inputmode="decimal" value="{{ $file?->annual_leave_days }}" placeholder="{{ rtrim(rtrim(number_format($allowances['annual'], 1), '0'), '.') }}"></div>
                <div class="field">
                    @include('hr.partials.person-picker', ['name' => 'buddy_id', 'id' => 'f-buddy-'.$person->id, 'label' => 'Buddy', 'value' => $file?->buddy_id, 'valueName' => $row['buddy'] ?? '', 'scope' => 'all', 'exclude' => $person->id, 'placeholder' => 'No buddy: type a name'])
                </div>
            </div>
        </fieldset>
        <fieldset>
            <legend>Personal</legend>
            <div class="fields">
                <div class="field"><label for="f-dob-{{ $person->id }}">Date of birth</label><input id="f-dob-{{ $person->id }}" name="date_of_birth" type="date" max="{{ $today->subDay()->toDateString() }}" value="{{ $file?->date_of_birth?->toDateString() }}"></div>
                <div class="field"><label for="f-nat-{{ $person->id }}">Nationality</label>@include('hr.partials.nationality', ['id' => 'f-nat-'.$person->id, 'current' => $file?->nationality, 'shared' => true])</div>
                <div class="field"><label for="f-ph-{{ $person->id }}">Personal phone</label><input id="f-ph-{{ $person->id }}" name="personal_phone" type="tel" inputmode="tel" maxlength="40" value="{{ $file?->personal_phone }}" placeholder="+971 50 123 4567" autocomplete="off"></div>
                <div class="field"><label for="f-em-{{ $person->id }}">Emergency contact</label><input id="f-em-{{ $person->id }}" name="emergency_contact" maxlength="160" value="{{ $file?->emergency_contact }}" placeholder="Name, relation and phone" autocomplete="off"></div>
            </div>
        </fieldset>
        <details class="hr-leaving" @if ($isLeaving) open @endif data-leaving>
            <summary>Leaving the company @if ($file?->exit_type)<span class="pill pill-amber">{{ EmployeeProfile::EXIT_TYPES[$file->exit_type] ?? $file->exit_type }}</span>@endif</summary>
            <div class="fields">
                <div class="field">
                    <label for="f-exit-type-{{ $person->id }}">Leaving: how</label>
                    <select id="f-exit-type-{{ $person->id }}" name="exit_type">
                        <option value="">Not leaving</option>
                        @foreach (EmployeeProfile::EXIT_TYPES as $value => $label)
                            <option value="{{ $value }}" @selected($file?->exit_type === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                @php $noticeMonths = $organisation->noticeMonths($person); @endphp
                <div class="field"><label for="f-res-{{ $person->id }}">Notice given on</label><input id="f-res-{{ $person->id }}" name="resigned_on" type="date" value="{{ $file?->resigned_on?->toDateString() }}" data-fill-target="#f-left-{{ $person->id }}" data-fill-months="{{ $noticeMonths }}" data-fill-note="Filled in from the {{ $noticeMonths }}-month notice period; change it if a different day was agreed."></div>
                <div class="field"><label for="f-left-{{ $person->id }}">Last working day</label><input id="f-left-{{ $person->id }}" name="left_on" type="date" value="{{ $file?->left_on?->toDateString() }}"></div>
                <div class="field"><label for="f-exit-{{ $person->id }}">Reason for leaving</label><input id="f-exit-{{ $person->id }}" name="exit_reason" maxlength="200" value="{{ $file?->exit_reason }}" list="hr-exit-reasons" autocomplete="off"></div>
                <div class="field">
                    <label for="f-rehire-{{ $person->id }}">Would rehire</label>
                    <select id="f-rehire-{{ $person->id }}" name="rehire_eligible">
                        <option value="">Not recorded</option>
                        <option value="1" @selected($file?->rehire_eligible === true)>Yes</option>
                        <option value="0" @selected($file?->rehire_eligible === false)>No</option>
                    </select>
                </div>
            </div>
        </details>
        <button type="submit" class="primary">Save employee file</button>
    </form>
    @endif

    <h3 id="leave-{{ $person->id }}">Leave in {{ $today->year }}</h3>
    <div class="scroll">
        <table class="hrc-no-export">
            <thead><tr><th>Kind of leave</th><th>Allowance</th><th>Taken</th><th>Waiting</th><th>Left</th></tr></thead>
            <tbody>
                @foreach ($row['balance'] as $line)
                    <tr>
                        <td>{{ $line['label'] }}</td>
                        <td>{{ LeaveDesk::days($line['allowance']) }}</td>
                        <td>{{ LeaveDesk::days($line['taken']) }}</td>
                        <td>{{ $line['waiting'] > 0 ? LeaveDesk::days($line['waiting']) : '—' }}</td>
                        <td>{{ LeaveDesk::days($line['left']) }} of {{ rtrim(rtrim(number_format($line['allowance'], 1), '0'), '.') }}@if ($policy['accrual'] && $line['available'] !== $line['left'])<br><span class="meta">{{ LeaveDesk::days($line['available']) }} earned so far</span>@endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @php $leaveTaken = $person->leaveRequests->sortByDesc('starts_on')->values(); @endphp
    @if ($leaveTaken->isEmpty())
        <p class="muted">No leave in {{ $today->year }} yet.</p>
    @else
        <details class="hr-action">
            <summary>Every request in {{ $today->year }} ({{ $leaveTaken->count() }})</summary>
            <div class="scroll">
                <table class="hrc-no-export">
                    <thead><tr><th>Leave</th><th>Dates</th><th>Days</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($leaveTaken as $request)
                            <tr>
                                <td>{{ $request->type->label() }}@if ($request->isImported())<br><span class="meta">Loaded from a file</span>@endif</td>
                                <td>{{ $request->period() }}</td>
                                <td>{{ LeaveDesk::days($request->days) }}</td>
                                <td><span class="pill pill-{{ $request->status->tone() }}">{{ $request->status->label() }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    @endif
    @foreach ($person->leaveAdjustments as $adjustment)
        <form method="POST" action="{{ route('hr.adjustments.destroy', $adjustment) }}" class="row" data-confirm="Remove this adjustment?">
            @csrf @method('DELETE')
            <span class="pill {{ $adjustment->days < 0 ? 'pill-amber' : 'pill-green' }}">{{ $adjustment->days > 0 ? '+' : '' }}{{ LeaveDesk::days($adjustment->days) }}</span>
            <span>{{ $adjustment->note }}</span>
            @if ($adjustment->status !== \App\Models\LeaveAdjustment::APPROVED)<span class="pill {{ $adjustment->status === \App\Models\LeaveAdjustment::PENDING ? 'pill-amber' : 'pill-red' }}">{{ $adjustment->status === \App\Models\LeaveAdjustment::PENDING ? 'Waiting for approval, not counted yet' : 'Declined, not counted' }}</span>@endif
            <button type="submit">Remove</button>
        </form>
    @endforeach
    <form method="POST" action="{{ route('hr.adjustments.store', $person) }}" class="row">
        @csrf
        <input type="hidden" name="year" value="{{ $today->year }}">
        <label class="hrc-sr-only" for="adj-days-{{ $person->id }}">Days to add or take off</label>
        <input id="adj-days-{{ $person->id }}" name="days" type="number" inputmode="decimal" min="-99" max="99" step="0.5" placeholder="Days, e.g. 3 or -2" required>
        <label class="hrc-sr-only" for="adj-note-{{ $person->id }}">What it is for</label>
        <input id="adj-note-{{ $person->id }}" name="note" maxlength="200" placeholder="What for: carried forward, taken before the system…" list="hr-adjustment-notes" autocomplete="off" required>
        <button type="submit">Adjust balance</button>
    </form>

    @foreach (\App\Hr\ChecklistKind::cases() as $kind)
        @php $steps = $person->employeeTasks->where('kind', $kind)->values(); @endphp
        <h3>{{ $kind->label() }} checklist @if ($steps->isNotEmpty())<span class="pill {{ $steps->whereNull('done_at')->isEmpty() ? 'pill-green' : 'pill-amber' }}">{{ $steps->whereNotNull('done_at')->count() }} of {{ $steps->count() }} done</span>@endif</h3>
        @if ($steps->isEmpty())
            <form method="POST" action="{{ route('hr.checklists.start', [$person, $kind->value]) }}">
                @csrf
                <button type="submit">Start {{ strtolower($kind->label()) }} checklist</button>
                <span class="meta">{{ count($templates[$kind->value]) }} steps from the template; each owner is told in the bell.</span>
            </form>
        @else
            <div class="scroll">
                <table class="hrc-no-export">
                    <thead><tr><th>Step</th><th>Owner</th><th>Due</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($steps as $task)
                            <tr>
                                <td>@if ($task->isDone())<s>{{ $task->title }}</s>@else{{ $task->title }}@endif</td>
                                <td>
                                    <form method="POST" action="{{ route('hr.tasks.update', $task) }}" class="row">
                                        @csrf @method('PUT')
                                        @include('hr.partials.person-picker', ['name' => 'assignee_id', 'id' => 't-own-'.$task->id, 'label' => 'Owner of '.$task->title, 'labelHidden' => true, 'value' => $task->assignee_id, 'valueName' => $task->assignee?->name ?? '', 'scope' => 'all', 'placeholder' => 'HR: type a name to hand it over'])
                                        <button type="submit" name="action" value="assign">Set</button>
                                    </form>
                                </td>
                                <td>{{ $task->due_on?->format('j M Y') ?? '—' }}</td>
                                <td>
                                    <div class="row">
                                        <form method="POST" action="{{ route('hr.tasks.update', $task) }}">
                                            @csrf @method('PUT')
                                            <button type="submit" name="action" value="{{ $task->isDone() ? 'reopen' : 'done' }}" @class(['primary' => ! $task->isDone()])>{{ $task->isDone() ? 'Reopen' : 'Done' }}</button>
                                        </form>
                                        <form method="POST" action="{{ route('hr.tasks.destroy', $task) }}" data-confirm="Remove this step?">
                                            @csrf @method('DELETE')
                                            <button type="submit">Remove</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <form method="POST" action="{{ route('hr.tasks.store', $person) }}" class="row">
                @csrf
                <input type="hidden" name="kind" value="{{ $kind->value }}">
                <label class="hrc-sr-only" for="t-new-{{ $kind->value }}-{{ $person->id }}">New step</label>
                <input id="t-new-{{ $kind->value }}-{{ $person->id }}" name="title" maxlength="200" placeholder="Another step" required>
                <button type="submit">Add step</button>
            </form>
        @endif
    @endforeach

    <h3>Documents</h3>
    @foreach ($row['documents'] as $document)
        <form method="POST" action="{{ route('hr.documents.destroy', $document) }}" class="row" data-confirm="Remove {{ $person->name }}'s {{ lcfirst($document->kind->label()) }}?">
            @csrf @method('DELETE')
            <span>{{ $document->kind->label() }}@if ($document->number) · {{ $document->number }}@endif</span>
            <span class="pill {{ $stagePill($document->stage($today)) }}">{{ $expiry($document) }}</span>
            @if ($document->document_id)<a href="{{ route('documents.view', $document->document_id) }}" target="_blank" rel="noopener">Open scan</a>@else<span class="meta">No scan</span>@endif
            <button type="submit">Remove</button>
        </form>
    @endforeach
    <form method="POST" action="{{ route('hr.documents.store', $person) }}" enctype="multipart/form-data">
        @csrf
        <div class="fields">
            <div class="field">
                <label for="d-kind-{{ $person->id }}">Add or renew a document</label>
                <select id="d-kind-{{ $person->id }}" name="kind" required data-replaces='@json($row['documents']->mapWithKeys(fn ($document) => [$document->kind->value => $document->kind->label().' on file, '.lcfirst($expiry($document))]))' data-replaces-note="#d-note-{{ $person->id }}">
                    @foreach (DocumentKind::cases() as $kind)
                        <option value="{{ $kind->value }}">{{ $kind->label() }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field"><label for="d-no-{{ $person->id }}">Number</label><input id="d-no-{{ $person->id }}" name="number" maxlength="60" autocomplete="off" spellcheck="false"></div>
            <div class="field"><label for="d-exp-{{ $person->id }}">Expires on</label><input id="d-exp-{{ $person->id }}" name="expires_on" type="date" min="{{ $today->toDateString() }}"></div>
            <div class="field"><label for="d-scan-{{ $person->id }}">Scan (PDF, JPG or PNG)</label><input id="d-scan-{{ $person->id }}" name="scan" type="file" accept=".pdf,.jpg,.jpeg,.png"></div>
        </div>
        <p class="meta" id="d-note-{{ $person->id }}" aria-live="polite"></p>
        <button type="submit">Save document</button>
        <span class="meta">Saving a passport, visa or ID again replaces the old one. The person and HR are warned 60, 30 and 7 days before it expires.</span>
    </form>
</section>
