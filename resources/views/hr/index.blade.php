@php
    use App\Hr\DocumentKind;
    use App\Hr\LeaveDesk;
    use App\Hr\LeaveStatus;
    use App\Hr\LeaveType;
    use App\Models\EmployeeProfile;

    $stagePill = fn (?string $stage): string => match ($stage) {
        'expired' => 'pill-red',
        '7', '30' => 'pill-amber',
        '60' => 'pill-gray',
        default => 'pill-green',
    };
    $expiry = function ($document) use ($today): string {
        if ($document->expires_on === null) {
            return 'No expiry date';
        }
        $left = $document->daysLeft($today);

        return $document->expires_on->format('j M Y').' · '.($left < 0 ? 'expired' : ($left === 0 ? 'today' : $left.' days left'));
    };
@endphp
<x-layouts.app title="HR Centre">
    @include('hr.partials.nav')
    <header class="hr-head">
        <div>
            <h1>HR Centre</h1>
            <p class="muted">Your leave, attendance, pay and requests in one place.</p>
        </div>
        @include('hr.partials.me')
    </header>
    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    @if ($managesHr)
        @include('hr.setup._card')
    @endif

    {{-- Requests waiting for this person: their direct reports', and for HR those of the people they look after. --}}
    @if ($toDecide->isNotEmpty())
        <div class="card" id="decide">
            <h2>Waiting for your decision ({{ $toDecideTotal }})</h2>
            @if ($toDecideTotal > $toDecide->count())
                <p class="meta">The {{ $toDecide->count() }} that start soonest are listed; the rest appear as these are decided.</p>
            @endif
            <div class="scroll">
                <table>
                    <thead><tr><th>Person</th><th>Leave</th><th>Dates</th><th>Days</th><th>Reason</th><th>Decision</th></tr></thead>
                    <tbody>
                        @php $leaveDesk = app(LeaveDesk::class); @endphp
                        @foreach ($toDecide as $request)
                            @php $left = ($leaveDesk->balance($request->user, $request->starts_on->year)[$request->type->value] ?? null)['available'] ?? null; @endphp
                            <tr>
                                <td>{{ $request->user->name }}@foreach ($decideNotes[$request->id] ?? [] as $line)<br><span class="meta">{{ $line }}</span>@endforeach</td>
                                <td>{{ $request->type->label() }}</td>
                                <td>{{ $request->period() }}</td>
                                <td>
                                    {{ LeaveDesk::days($request->days) }}
                                    @if ($left !== null)
                                        <br><span class="pill {{ $left - $request->days < 0 ? 'pill-red' : 'pill-gray' }}">{{ LeaveDesk::days($left) }} {{ $policy['accrual'] ? 'earned and unused' : 'left' }}</span>
                                    @endif
                                </td>
                                <td>{{ $request->reason ?: '—' }}@if ($request->requester)<br><span class="meta">Asked for by {{ $request->requester->name }} in HR, on their behalf</span>@endif @if ($request->document_id)<br><a href="{{ route('documents.view', $request->document_id) }}" target="_blank" rel="noopener">Open the attached document</a>@endif</td>
                                <td>
                                    <form method="POST" action="{{ route('hr.leave.decide', $request) }}" class="row">
                                        @csrf @method('PUT')
                                        <label class="hrc-sr-only" for="note-{{ $request->id }}">Note for {{ $request->user->name }}</label>
                                        <input id="note-{{ $request->id }}" name="note" maxlength="300" placeholder="Note (needed to decline)">
                                        <button type="submit" name="decision" value="approve" class="primary">Approve</button>
                                        <button type="submit" name="decision" value="decline">Decline</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @include('hr.approvals._centre')

    {{-- Changes someone in HR asks for on their own file: their manager decides them here. --}}
    @if ($changesToDecide->isNotEmpty())
        <div class="card" id="decide-changes">
            <h2>Staff file changes waiting for your decision ({{ $changesToDecide->count() }})</h2>
            <p class="muted">These people work in HR, so you approve changes to their own file. Nothing changes until you do.</p>
            @foreach ($changesToDecide as $item)
                @include('hr.movements.partials.change-request-decision', ['item' => $item, 'from' => 'centre'])
                @unless ($loop->last)<hr>@endunless
            @endforeach
        </div>
    @endif

    @if ($myTasks->isNotEmpty())
        <div class="card" id="tasks">
            <h2>My onboarding and exit steps ({{ $myTasks->count() }})</h2>
            <div class="scroll">
                <table>
                    <thead><tr><th>Step</th><th>For</th><th>Due</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($myTasks as $task)
                            <tr>
                                <td>{{ $task->title }}@if ($task->assignee_id !== auth()->id())<br><span class="meta">Covering for {{ $task->assignee?->name }}</span>@endif</td>
                                <td>{{ $task->user_id === auth()->id() ? 'You' : $task->user->name }} <span class="pill pill-gray">{{ $task->kind->label() }}</span></td>
                                <td>@if ($task->due_on)<span class="pill {{ $task->due_on->lessThan($today) ? 'pill-red' : 'pill-gray' }}">{{ $task->due_on->format('j M Y') }}</span>@endif</td>
                                <td>
                                    <form method="POST" action="{{ route('hr.tasks.update', $task) }}">
                                        @csrf @method('PUT')
                                        <input type="hidden" name="from" value="tasks">
                                        <button type="submit" name="action" value="done" class="primary">Done</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @php
        $hrTabs = array_filter([
            'tab-home' => ['Overview', count($overview['todo']) ?: null],
            'tab-leave' => ['My leave', null],
            'tab-letters' => ['My letters', null],
            'tab-details' => ['My documents and contacts', $mySubmissions->where('status', 'declined')->count() ?: null],
            'tab-people' => $managesHr ? ['People', ($attentionTotal + $documentChecks->count()) ?: null] : null,
            'tab-issue' => $managesHr ? ['Letters to issue', $lettersWaitingTotal ?: null] : null,
        ]);
    @endphp
    <div class="hr-tabs" data-hr-tabs="{{ $errors->any() || session('hr_error') ? '' : 'first' }}">
        <div class="hr-tablist" aria-label="HR Centre sections">
            @foreach ($hrTabs as $tabId => [$tabLabel, $tabCount])
                @if ($tabId === 'tab-people')<span class="hr-tab-divider" aria-hidden="true">HR</span>@endif
                <a href="#{{ $tabId }}" class="hr-tab" data-tab="{{ $tabId }}">{{ $tabLabel }}@if ($tabCount)<span class="hr-tab-count">{{ $tabCount }}</span>@endif</a>
            @endforeach
        </div>

    @include('hr._overview')

    <section class="hr-panel" id="tab-leave" aria-label="My leave">
    <div class="card" id="me">
        <h2>My leave in {{ $today->year }}</h2>
        <p class="muted">{{ app(\App\Hr\LeaveRules\LeaveCalendar::class)->describe(auth()->user()) }}</p>
        <dl class="hr-balances">
            @foreach ($balance as $line)
                <div class="hr-balance">
                    <dt>{{ $line['label'] }}</dt>
                    <dd>
                        <strong class="hr-balance-left">{{ rtrim(rtrim(number_format($line['left'], 1), '0'), '.') }}</strong>
                        <span class="muted">of {{ rtrim(rtrim(number_format($line['allowance'], 1), '0'), '.') }} days left</span>
                        @if ($line['allowance'] > 0)
                            <span class="hr-meter" aria-hidden="true"><span style="width:{{ max(0, min(100, round(($line['allowance'] - $line['left']) / $line['allowance'] * 100))) }}%"></span></span>
                        @endif
                        @if ($line['waiting'] > 0)<span class="pill pill-amber">{{ LeaveDesk::days($line['waiting']) }} waiting</span>@endif
                        @if ($line['available'] !== $line['left'])<span class="meta">{{ LeaveDesk::days($line['available']) }} earned and unused so far; leave is earned month by month</span>@endif
                        @if ($line['adjusted'] != 0)<span class="meta">Includes {{ LeaveDesk::days($line['adjusted']) }} carried forward or adjusted</span>@endif
                    </dd>
                </div>
            @endforeach
        </dl>

        <h3 id="ask-leave">Ask for leave</h3>
        @php
            $leaveRules = app(LeaveDesk::class)->typesFor(auth()->user());
            $leaveNotes = collect($leaveRules)->map(fn ($rule): ?string => implode(', ', array_filter([
                $rule->maxDays !== null ? 'at most '.LeaveDesk::days($rule->maxDays).' in one request' : null,
                $rule->minServiceMonths ? 'after '.$rule->minServiceMonths.' months of service' : null,
                $rule->needsAttachment ? 'needs a document'.($rule->attachmentOverDays > 0 ? ' when longer than '.LeaveDesk::days($rule->attachmentOverDays) : '') : null,
                $rule->halfDayAllowed ? null : 'no half days',
                $rule->counting === 'calendar' ? 'counted in calendar days' : null,
            ])) ?: null)->filter();
            $chosenType = old('type', array_key_first($leaveRules));
            $leaveFormData = $leaveForm;
            foreach ($leaveFormData['types'] as $typeKey => $typeData) {
                $leaveFormData['types'][$typeKey]['note'] = $leaveNotes[$typeKey] ?? null;
            }
        @endphp
        <script type="application/json" id="hr-leave-data">@json($leaveFormData)</script>
        <form method="POST" action="{{ route('hr.leave.store') }}" enctype="multipart/form-data" class="hr-leave-form" data-leave-form>
            @csrf
            <div class="hr-leave-fields">
                <fieldset class="hr-choice">
                    <legend>Kind of leave</legend>
                    <div class="hr-chips">
                        @foreach ($leaveRules as $rule)
                            <label class="hr-chip">
                                <input type="radio" name="type" value="{{ $rule->key }}" @checked($chosenType === $rule->key) required>
                                <span>{{ $rule->label }}@isset($balance[$rule->key])<small>{{ LeaveDesk::days($balance[$rule->key][$policy['accrual'] && $rule->key === 'annual' ? 'available' : 'left']) }} left</small>@endisset</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
                <div class="fields hr-dates">
                    <div class="field">
                        <label for="leave-start">First day</label>
                        <input id="leave-start" name="starts_on" type="date" value="{{ old('starts_on') }}" required>
                    </div>
                    <div class="field">
                        <label for="leave-end">Last day</label>
                        <input id="leave-end" name="ends_on" type="date" value="{{ old('ends_on') }}" required>
                    </div>
                    <div class="field hr-half">
                        <label><input type="checkbox" name="half_day" value="1" @checked(old('half_day')) data-half-day> Half day</label>
                        <span class="meta" data-half-note>One date only</span>
                    </div>
                </div>
                <div class="field">
                    @include('hr.partials.person-picker', ['name' => 'replacement_id', 'id' => 'leave-cover', 'label' => 'Who covers for you (optional)', 'value' => old('replacement_id'), 'valueName' => '', 'scope' => 'all', 'exclude' => auth()->id(), 'placeholder' => 'Type a colleague\'s name'])
                    <span class="meta">Once the leave is approved, they get your work notices and tasks during it, and decide for you.</span>
                </div>
                <div class="field">
                    <label for="leave-reason">Reason (optional)</label>
                    <input id="leave-reason" name="reason" maxlength="500" value="{{ old('reason') }}" placeholder="e.g. family visit">
                </div>
                <div class="field" data-attachment-field>
                    <label for="leave-attachment">Supporting document (PDF, JPG or PNG) <span data-attachment-need></span></label>
                    <input id="leave-attachment" name="attachment" type="file" accept=".pdf,.jpg,.jpeg,.png">
                    <span class="meta">For example a medical certificate. Only you, your manager and HR can open it.</span>
                </div>
                @if ($leaveNotes->isNotEmpty())
                    <p class="meta" data-leave-notes>@foreach ($leaveNotes as $key => $note){{ $leaveRules[$key]->label }}: {{ $note }}. @endforeach</p>
                @endif
            </div>
            <aside class="hr-leave-summary" aria-live="polite" data-leave-summary hidden>
                <p class="hr-summary-days"><strong data-sum-days>—</strong> <span data-sum-unit>days</span></p>
                <p class="hr-summary-dates" data-sum-dates>Pick your first and last day.</p>
                <ul class="hr-summary-notes" data-sum-notes></ul>
            </aside>
            <div class="hr-leave-send">
                <button type="submit" class="primary">Send for approval</button>
                <span class="meta">Goes to {{ $goesTo }}.</span>
            </div>
        </form>

        <h3>My requests</h3>
        @if ($myRequests->isEmpty())
            <p class="muted">No leave asked for yet.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Leave</th><th>Dates</th><th>Days</th><th>Status</th><th>Decided by</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($myRequests as $request)
                            <tr>
                                <td>{{ $request->type->label() }}@if ($request->requester)<br><span class="meta">Asked for by {{ $request->requester->name }} in HR</span>@endif @if ($request->document_id)<br><a href="{{ route('documents.view', $request->document_id) }}" target="_blank" rel="noopener">Open my document</a>@endif</td>
                                <td>{{ $request->period() }}</td>
                                <td>{{ LeaveDesk::days($request->days) }}</td>
                                <td><span class="pill pill-{{ $request->status->tone() }}">{{ $request->status->label() }}</span></td>
                                <td>{{ $request->decider?->name ?? '—' }}@foreach ($decideNotes[$request->id] ?? [] as $line)<br><span class="meta">{{ $line }}</span>@endforeach @if ($request->decision_note)<br><span class="meta">{{ $request->decision_note }}</span>@endif</td>
                                <td>
                                    @if ($request->status === LeaveStatus::Pending || ($request->status === LeaveStatus::Approved && $request->starts_on->greaterThan($today)))
                                        <form method="POST" action="{{ route('hr.leave.cancel', $request) }}" data-confirm="Cancel this leave?">
                                            @csrf @method('DELETE')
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

    @if (app(\App\Hr\HrSections::class)->isOn('comp_off'))
        @include('hr.leave-rules._comp-off')
    @endif

    <div class="card" id="away">
        <h2>Who is away in the next {{ \App\Hr\HrOverview::AWAY_DAYS }} days</h2>
        @if ($away->isEmpty())
            <p class="muted">Nobody has approved leave coming up.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Person</th><th>Dates</th><th>Working days</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($away as $request)
                            <tr>
                                <td>{{ $request->user->name }}</td>
                                <td>{{ $request->period() }}</td>
                                <td>{{ LeaveDesk::days($request->days) }}</td>
                                <td>@if ($request->starts_on->lessThanOrEqualTo($today))<span class="pill pill-blue">Away now</span>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    </section>

    <section class="hr-panel" id="tab-letters" aria-label="My letters">
    @php $myPayslips = app(\App\Hr\Payroll\Payslips::class)->of(auth()->user()); @endphp
    @if ($myPayslips->isNotEmpty())
        <div class="card" id="my-payslips">
            <h2>My payslips</h2>
            @include('hr.payroll.partials.payslips', ['payslipLines' => $myPayslips->take(12)])
            <p class="meta">Loans and older payslips are on <a href="{{ route('hr.people.file', auth()->id()) }}#payslips">My file</a>.</p>
        </div>
    @endif
    <div class="card" id="my-letters">
        <h2>Letters from HR</h2>
        <form method="POST" action="{{ route('hr.letters.store') }}">
            @csrf
            <div class="fields">
                <div class="field">
                    <label for="letter-type">Letter</label>
                    <select id="letter-type" name="type" required>
                        @foreach (\App\Hr\LetterType::cases() as $type)
                            <option value="{{ $type->value }}">{{ $type->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field"><label for="letter-to">Addressed to (bank, embassy…)</label><input id="letter-to" name="addressed_to" maxlength="160" placeholder="Whom it may concern" list="hr-addressees" autocomplete="off"></div>
                <div class="field"><label for="letter-purpose">What it is for</label><input id="letter-purpose" name="purpose" maxlength="300" placeholder="e.g. opening a bank account" list="hr-purposes" autocomplete="off"></div>
            </div>
            <datalist id="hr-addressees">@foreach ($suggestions['addressed_to'] as $suggestion)<option value="{{ $suggestion }}">@endforeach</datalist>
            <datalist id="hr-purposes">@foreach ($suggestions['purposes'] as $suggestion)<option value="{{ $suggestion }}">@endforeach</datalist>
            <button type="submit" class="primary">Ask HR for this letter</button>
        </form>
        @if ($myLetters->isNotEmpty())
            <div class="scroll">
                <table>
                    <thead><tr><th>Letter</th><th>Addressed to</th><th>Asked on</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($myLetters as $letter)
                            <tr>
                                <td>{{ $letter->type->label() }}</td>
                                <td>{{ $letter->addressed_to ?: 'Whom it may concern' }}</td>
                                <td>{{ $letter->created_at->format('j M Y') }}</td>
                                <td>
                                    <span class="pill pill-{{ ['requested' => 'amber', 'issued' => 'green', 'declined' => 'red'][$letter->status] ?? 'gray' }}">{{ ['requested' => 'With HR', 'issued' => 'Issued', 'declined' => 'Declined'][$letter->status] ?? $letter->status }}</span>
                                    @if ($letter->decision_note)<br><span class="meta">{{ $letter->decision_note }}</span>@endif
                                </td>
                                <td>@if ($letter->isIssued())<a href="{{ route('hr.letters.pdf', $letter) }}">Download PDF</a> <span class="meta">{{ $letter->reference }}</span>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    </section>

    <section class="hr-panel" id="tab-details" aria-label="My documents and contacts">
    <div class="card" id="documents">
        <h2>My documents and contact details</h2>
        @if ($myBuddy)
            <p>Your buddy is <strong>{{ $myBuddy }}</strong>: ask them anything while you settle in.</p>
        @endif
        @if ($myDocuments->isEmpty())
            <p class="muted">There is no passport, visa or ID on your file yet. Send HR a copy below.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Document</th><th>Expires</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($myDocuments as $document)
                            @php $documentStage = $document->stage($today); @endphp
                            <tr>
                                <td>{{ $document->kind->label() }}</td>
                                <td>
                                    <span class="pill {{ $stagePill($documentStage) }}">{{ $expiry($document) }}</span>
                                    @if ($document->document_id) <a href="{{ route('documents.view', $document->document_id) }}" target="_blank" rel="noopener">Open scan</a>@endif
                                </td>
                                <td>
                                    @if ($mySubmissions->contains(fn ($sent) => $sent->status === 'waiting' && $sent->kind === $document->kind))
                                        <span class="meta">New copy with HR</span>
                                    @else
                                        <a href="#send-document" class="{{ $documentStage !== null ? 'hr-renew hr-renew-due' : 'hr-renew' }}" data-send-kind="{{ $document->kind->value }}">{{ $documentStage === 'expired' ? 'Send the renewed one' : 'Send a new copy' }}</a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($mySubmissions->isNotEmpty())
            <h3>Copies you sent</h3>
            <ul class="hr-sent">
                @foreach ($mySubmissions as $sent)
                    <li>
                        <span><strong>{{ $sent->kind->label() }}</strong>@if ($sent->expires_on) · expires {{ $sent->expires_on->format('j M Y') }}@endif · sent {{ $sent->created_at->format('j M') }}</span>
                        @if ($sent->status === 'waiting')
                            <span class="pill pill-amber">Waiting for HR to check</span>
                            <a href="{{ route('documents.view', $sent->document_id) }}" target="_blank" rel="noopener">Open scan</a>
                            <form method="POST" action="{{ route('hr.me.documents.withdraw', $sent) }}" data-confirm="Take back the {{ lcfirst($sent->kind->label()) }} you sent?">
                                @csrf @method('DELETE')
                                <button type="submit">Take back</button>
                            </form>
                        @else
                            <span class="pill pill-red">Not accepted</span>
                            <span>{{ $sent->reason }} <a href="#send-document" data-send-kind="{{ $sent->kind->value }}">Send it again</a></span>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        <details class="hr-action" id="send-document" @if ($errors->hasAny(['kind', 'number', 'expires_on', 'scan'])) open @endif>
            <summary>Send HR a document</summary>
            <form method="POST" action="{{ route('hr.me.documents.store') }}" enctype="multipart/form-data">
                @csrf
                <div class="fields">
                    <div class="field">
                        <label for="own-d-kind">Document</label>
                        <select id="own-d-kind" name="kind" required>
                            @foreach (DocumentKind::cases() as $kind)
                                <option value="{{ $kind->value }}" @selected(old('kind') === $kind->value)>{{ $kind->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field"><label for="own-d-no">Number (optional)</label><input id="own-d-no" name="number" maxlength="60" autocomplete="off" spellcheck="false" value="{{ old('number') }}"></div>
                    <div class="field"><label for="own-d-exp">Expires on</label><input id="own-d-exp" name="expires_on" type="date" min="{{ $today->toDateString() }}" value="{{ old('expires_on') }}"></div>
                    <div class="field"><label for="own-d-scan">Scan or clear photo (PDF, JPG or PNG)</label><input id="own-d-scan" name="scan" type="file" accept=".pdf,.jpg,.jpeg,.png" required></div>
                </div>
                <button type="submit">Send to HR</button>
                <span class="meta">HR checks the copy against the date before it goes on your file. Until then the one on file stays.</span>
            </form>
        </details>

        <h3>Contact details</h3>
        <form method="POST" action="{{ route('hr.me.update') }}">
            @csrf @method('PUT')
            <div class="fields">
                <div class="field">
                    <label for="own-phone">Personal phone</label>
                    <input id="own-phone" name="personal_phone" type="tel" inputmode="tel" autocomplete="tel" placeholder="+971 50 123 4567" maxlength="40" value="{{ old('personal_phone', $myProfile?->personal_phone) }}">
                </div>
                <div class="field">
                    <label for="own-emergency">Emergency contact (name and phone)</label>
                    <input id="own-emergency" name="emergency_contact" maxlength="160" placeholder="e.g. Sara Khan, sister, +971 55 765 4321" value="{{ old('emergency_contact', $myProfile?->emergency_contact) }}">
                </div>
            </div>
            <button type="submit">Save my contact details</button>
            <span class="meta">Only you and HR see these.</span>
        </form>
    </div>

    </section>

    @if ($managesHr)
        <section class="hr-panel" id="tab-people" aria-label="People">
        <div class="card" id="attention">
            <h2>Needs HR attention ({{ $attentionTotal }})</h2>
            @if ($attention === [])
                <p class="muted">Nothing is expiring, no probation is about to end and nobody is over their leave allowance.</p>
            @else
                <div class="scroll" data-no-find>
                    <table class="hrc-no-export">
                        <thead><tr><th>Person</th><th>What</th></tr></thead>
                        <tbody>
                            @foreach ($attention as $item)
                                <tr><td><a href="{{ route('hr.index', ['person' => $item['person']]) }}#person-{{ $item['person'] }}">{{ $item['who'] }}</a></td><td><span class="pill pill-{{ $item['tone'] }}">{{ $item['what'] }}</span></td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($attentionTotal > count($attention))
                    <p class="meta">The {{ count($attention) }} most urgent of {{ $attentionTotal }} are shown. Find anyone else in the <a href="{{ route('hr.people.index') }}">people directory</a>.</p>
                @endif
            @endif
            <p class="meta">
                Headcount {{ $headcount['total'] }} · joined in {{ $today->year }}: {{ $headcount['joined'] }} · left in {{ $today->year }}: {{ $headcount['left'] }}
                @foreach ($headcount['departments'] as $department => $count) · {{ $department }} {{ $count }}@endforeach
            </p>
        </div>

        @if ($documentChecks->isNotEmpty())
            <div class="card" id="document-checks">
                <h2>Documents to check ({{ $documentChecks->count() }})</h2>
                <p class="muted">People sent these themselves. Open the scan, correct the number or date if it reads differently, then file it or say why not.</p>
                @foreach ($documentChecks as $check)
                    @php $onFile = $check->kind === DocumentKind::Other ? null : $check->user?->employeeDocuments->firstWhere('kind', $check->kind); @endphp
                    <form method="POST" action="{{ route('hr.document-checks.decide', $check) }}" class="hr-check">
                        @csrf @method('PUT')
                        <p>
                            <strong>{{ $check->user?->name }}</strong> · {{ $check->kind->label() }} · sent {{ $check->created_at->format('j M Y') }}
                            · <a href="{{ route('documents.view', $check->document_id) }}" target="_blank" rel="noopener">Open scan</a>
                            <br><span class="meta">{{ $onFile ? 'Replaces the one on file, '.lcfirst($expiry($onFile)).'.' : 'Nothing of this kind is on file yet.' }}</span>
                        </p>
                        <div class="fields">
                            <div class="field"><label for="ck-no-{{ $check->id }}">Number</label><input id="ck-no-{{ $check->id }}" name="number" maxlength="60" autocomplete="off" spellcheck="false" value="{{ $check->number }}"></div>
                            <div class="field"><label for="ck-exp-{{ $check->id }}">Expires on</label><input id="ck-exp-{{ $check->id }}" name="expires_on" type="date" value="{{ $check->expires_on?->toDateString() }}"></div>
                            <div class="field"><label for="ck-why-{{ $check->id }}">Reason, if not accepted</label><input id="ck-why-{{ $check->id }}" name="reason" maxlength="255" placeholder="e.g. The photo is cut off at the bottom"></div>
                        </div>
                        <button type="submit" name="decision" value="approve" class="primary">File it</button>
                        <button type="submit" name="decision" value="decline">Not accepted</button>
                    </form>
                @endforeach
            </div>
        @endif

        <div class="card" id="people">
            <h2>People</h2>
            <p class="muted">Open one person to keep their employee file, leave, checklists and documents here. Names, roles, managers and departments are kept on <a href="{{ route('hr.accounts.index') }}">Staff accounts</a>.</p>
            <form method="GET" action="{{ route('hr.index') }}" class="hr-find-person">
                @include('hr.partials.person-picker', ['name' => 'person', 'id' => 'open-person', 'label' => 'Find a person', 'value' => $person['user']->id ?? null, 'valueName' => $person['user']->name ?? '', 'scope' => 'managed', 'required' => true, 'placeholder' => 'Name, email or employee no.'])
                <button type="submit" class="primary">Open</button>
            </form>
            <form method="GET" action="{{ route('hr.people.index') }}" class="hr-find-person">
                <label for="directory-search" class="hrc-sr-only">Search the people directory</label>
                <input id="directory-search" name="q" type="search" placeholder="Search the directory" autocomplete="off">
                <button type="submit">Search</button>
                <a href="{{ route('hr.people.index') }}">Open the people directory</a>
            </form>
            @if (Route::has('hr.document-upload.index'))<p><a href="{{ route('hr.document-upload.index') }}">Upload many documents at once</a></p>@endif

            <template id="hr-nationality-options">@foreach ($suggestions['nationalities'] as $suggestion)<option value="{{ $suggestion }}">{{ $suggestion }}</option>@endforeach</template>
            <datalist id="hr-exit-reasons">@foreach ($suggestions['exit_reasons'] as $suggestion)<option value="{{ $suggestion }}">@endforeach</datalist>
            <datalist id="hr-adjustment-notes">@foreach ($suggestions['adjustment_notes'] as $suggestion)<option value="{{ $suggestion }}">@endforeach</datalist>

            @if ($person !== null)
                @include('hr.partials.person-file', ['row' => $person])
            @endif
        </div>

        @include('hr.partials.leave-on-behalf')

        </section>

        <section class="hr-panel" id="tab-issue" aria-label="Letters to issue">
        <div class="card" id="letters">
            <h2>Letters to issue ({{ $lettersWaitingTotal }})</h2>
            @if ($lettersWaitingTotal > $lettersWaiting->count())
                <p class="meta">The {{ $lettersWaiting->count() }} asked for first are listed; the rest appear as these are issued or declined.</p>
            @endif
            @if (session('hr_verified'))
                <p><span class="pill {{ session('hr_verified')['genuine'] ? 'pill-green' : 'pill-red' }}">{{ session('hr_verified')['text'] }}</span></p>
            @endif
            @forelse ($lettersWaiting as $letter)
                <details @if ($loop->first) open @endif>
                    <summary>{{ $letter->type->label() }} for {{ $letter->user->name }}, asked on {{ $letter->created_at->format('j M Y') }}</summary>
                    <p class="meta">To: {{ $letter->addressed_to ?: 'Whom it may concern' }}@if ($letter->purpose) · For: {{ $letter->purpose }}@endif</p>
                    @if ($letter->user_id === auth()->id())
                        <p class="muted">This is your own letter: someone else in HR, or an administrator, issues it.</p>
                    @elseif (! $letter->handles)
                        <p class="muted">A salary certificate shows pay, so HR whose access includes pay issues it.</p>
                    @else
                        <form method="POST" action="{{ route('hr.letters.update', $letter) }}">
                            @csrf @method('PUT')
                            <label for="letter-body-{{ $letter->id }}">Text of the letter. Fill in or remove everything in [square brackets].</label>
                            <textarea id="letter-body-{{ $letter->id }}" name="body" rows="9" maxlength="5000" class="hrc-input" style="width:100%">{{ $letter->draft }}</textarea>
                            <div class="row">
                                <button type="submit" name="action" value="issue" class="primary">Issue letter</button>
                                <label class="hrc-sr-only" for="letter-note-{{ $letter->id }}">Why it is declined</label>
                                <input id="letter-note-{{ $letter->id }}" name="note" maxlength="200" placeholder="Reason (needed to decline)">
                                <button type="submit" name="action" value="decline">Decline</button>
                            </div>
                        </form>
                    @endif
                </details>
            @empty
                <p class="muted">No letter is waiting.</p>
            @endforelse

            <h3>Raise a letter for someone</h3>
            <form method="POST" action="{{ route('hr.letters.store') }}" class="row">
                @csrf
                @include('hr.partials.person-picker', ['name' => 'member', 'id' => 'raise-member', 'label' => 'Person', 'labelHidden' => true, 'scope' => 'managed', 'required' => true, 'exclude' => auth()->id(), 'placeholder' => 'Type a name'])
                <label class="hrc-sr-only" for="raise-type">Letter</label>
                <select id="raise-type" name="type" required>
                    @foreach (\App\Hr\LetterType::cases() as $type)
                        <option value="{{ $type->value }}">{{ $type->label() }}</option>
                    @endforeach
                </select>
                <label class="hrc-sr-only" for="raise-to">Addressed to</label>
                <input id="raise-to" name="addressed_to" maxlength="160" placeholder="Addressed to" list="hr-addressees" autocomplete="off">
                <button type="submit">Draft letter</button>
            </form>

            <h3>Check a verification code</h3>
            <form method="POST" action="{{ route('hr.letters.verify') }}" class="row">
                @csrf
                <label class="hrc-sr-only" for="verify-code">Verification code</label>
                <input id="verify-code" name="code" maxlength="40" placeholder="Code printed at the foot of the letter" required>
                <button type="submit">Check</button>
            </form>

            @if ($lettersIssued->isNotEmpty())
                <h3>Issued letters</h3>
                <div class="scroll">
                    <table>
                        <thead><tr><th>Reference</th><th>Person</th><th>Letter</th><th>Addressed to</th><th>Issued</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($lettersIssued as $letter)
                                <tr>
                                    <td>{{ $letter->reference }}</td>
                                    <td>{{ $letter->user->name }}</td>
                                    <td>{{ $letter->type->label() }}</td>
                                    <td>{{ $letter->addressed_to ?: 'Whom it may concern' }}</td>
                                    <td>{{ $letter->issued_at->format('j M Y') }}</td>
                                    <td>@if ($letter->handles)<a href="{{ route('hr.letters.pdf', $letter) }}">Download PDF</a>@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        </section>

        {{-- An older link or redirect to "#person-12" opens that person's records, which load only when asked for. --}}
        <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
            (function () {
                var match = /^#person-(\d+)$/.exec(location.hash);
                if (match && new URLSearchParams(location.search).get('person') !== match[1]) {
                    location.replace('{{ route('hr.index') }}?person=' + match[1] + location.hash);
                }
            })();
        </script>
    @endif
    </div>
</x-layouts.app>
