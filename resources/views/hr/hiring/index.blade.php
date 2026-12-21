@php
    use App\Models\EmployeeProfile;
    use App\Models\HrApplication;
    use App\Models\HrCandidate;
    use App\Models\HrInterview;
    use App\Models\HrReferralReward;
    use App\Models\HrRequisition;
@endphp
<x-layouts.app title="Hiring">
    @include('hr.partials.nav')
    <h1>Hiring</h1>
    <p class="muted">
        @if ($manages)
            Requisitions, candidates, interviews and offers. Candidates' details are seen only by HR, the hiring manager and the interviewers.
        @elseif ($isViewer)
            The requisitions and headcount of the companies you look after. Candidates are seen only by HR, the hiring manager and the interviewers.
        @elseif ($canRaise)
            Ask to hire for your team, follow the approval, and fill in the evaluations of the interviews you are on.
        @else
            The interviews you are on. Fill in your evaluation after each one.
        @endif
    </p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    @if ($waiting->isNotEmpty())
        <div class="card" id="waiting">
            <h2>Waiting for your approval ({{ $waiting->count() }})</h2>
            <div class="scroll">
                <table>
                    <thead><tr><th>Requisition</th><th>Raised by</th><th>Headcount</th><th>Step</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($waiting as $item)
                            <tr>
                                <td>{{ $item->title }}</td>
                                <td>{{ $item->requester?->name }}</td>
                                <td>{{ $item->headcount }}</td>
                                <td>{{ $item->statusLabel() }}</td>
                                <td><a href="{{ route('hr.hiring.requisitions.show', $item) }}">Open</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if ($myInterviews->isNotEmpty())
        <div class="card" id="my-interviews">
            <h2>My interviews</h2>
            <div class="scroll">
                <table>
                    <thead><tr><th>When</th><th>Candidate</th><th>Requisition</th><th>Mode</th><th>My evaluation</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($myInterviews as $evaluation)
                            @php $interview = $evaluation->interview; @endphp
                            <tr>
                                <td>{{ $interview?->scheduled_at->format('j M Y, H:i') }}</td>
                                <td>{{ $interview?->application?->candidate?->name }}</td>
                                <td>{{ $interview?->application?->requisition?->title }}</td>
                                <td>{{ $interview?->modeLabel() }}</td>
                                <td>@if ($evaluation->submitted_at)<span class="pill pill-green">Done</span>@else<span class="pill pill-amber">To fill in</span>@endif</td>
                                <td>@if ($interview?->application)<a href="{{ route('hr.hiring.applications.show', $interview->application) }}#interviews">Open</a>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if ($canRaise)
        <div class="card" id="raise">
            <h2>Raise a requisition</h2>
            <details class="hr-action" @if ($errors->any() || old('title')) open @endif>
                <summary>New requisition</summary>
                <form method="POST" action="{{ route('hr.hiring.requisitions.store') }}" style="margin-top:10px">
                    @csrf
                    <div class="fields">
                        <div class="field"><label for="req-title">Job title</label><input id="req-title" name="title" required maxlength="160" value="{{ old('title') }}"></div>
                        <div class="field">
                            <label for="req-department">Department</label>
                            <select id="req-department" name="department_id">
                                <option value="">None</option>
                                @foreach ($departments as $department)
                                    <option value="{{ $department->id }}" @selected((string) old('department_id') === (string) $department->id)>{{ $department->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="req-company">Company</label>
                            <select id="req-company" name="company_id">
                                <option value="">None</option>
                                @foreach ($companies as $company)
                                    <option value="{{ $company->id }}" @selected((string) old('company_id') === (string) $company->id)>{{ $company->name }} ({{ $company->country }})</option>
                                @endforeach
                            </select>
                        </div>
                        @if (($positions ?? collect())->isNotEmpty())
                            <div class="field">
                                <label for="req-position">Against a position (optional)</label>
                                <select id="req-position" name="position_id">
                                    <option value="">None</option>
                                    @foreach ($positions as $position)
                                        <option value="{{ $position['id'] }}" @selected((string) old('position_id') === (string) $position['id'])>{{ $position['label'] }} ({{ $position['free'] }} free)</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif
                        <div class="field">
                            <label for="req-grade">Grade</label>
                            <select id="req-grade" name="grade_id">
                                <option value="">None</option>
                                @foreach ($grades as $grade)
                                    <option value="{{ $grade->id }}" @selected((string) old('grade_id') === (string) $grade->id)>{{ $grade->code }} · {{ $grade->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="req-reason">Reason</label>
                            <select id="req-reason" name="reason" required>
                                @foreach (HrRequisition::REASONS as $value => $label)
                                    <option value="{{ $value }}" @selected(old('reason', 'new') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="req-replaces">Replacing (for a replacement)</label>
                            <select id="req-replaces" name="replaces_user_id">
                                <option value="">Nobody</option>
                                @foreach ($leavers as $leaver)
                                    <option value="{{ $leaver->id }}" @selected((string) old('replaces_user_id') === (string) $leaver->id)>{{ $leaver->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field"><label for="req-headcount">How many people</label><input id="req-headcount" type="number" name="headcount" min="1" max="50" required value="{{ old('headcount', 1) }}"></div>
                        <div class="field"><label for="req-budget">Budgeted monthly salary, each</label><x-hr.money-input id="req-budget" name="budget_monthly" :value="old('budget_monthly')" :currency="null" /></div>
                        <div class="field"><label for="req-location">Location</label><input id="req-location" name="location" maxlength="120" value="{{ old('location') }}"></div>
                        <div class="field">
                            <label for="req-type">Employment type</label>
                            <select id="req-type" name="employment_type" required>
                                @foreach (EmployeeProfile::EMPLOYMENT_TYPES as $value => $label)
                                    <option value="{{ $value }}" @selected(old('employment_type', 'employee') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        @if ($manages)
                            <div class="field">
                                @include('hr.partials.person-picker', ['name' => 'hiring_manager_id', 'id' => 'req-manager', 'label' => 'Hiring manager', 'value' => old('hiring_manager_id'), 'valueName' => null, 'scope' => 'all', 'placeholder' => 'Me, or type a name'])
                            </div>
                        @endif
                    </div>
                    <div class="field">
                        <label for="req-description">Job description</label>
                        <textarea id="req-description" name="description" rows="5" maxlength="5000" class="hrc-input" style="width:100%">{{ old('description') }}</textarea>
                    </div>
                    <p class="muted">It is saved as a draft. When you send it for approval it goes to your manager first, then HR.</p>
                    <button type="submit" class="primary">Save draft</button>
                </form>
            </details>
        </div>
    @endif

    @if ($requisitions->isNotEmpty() || $manages || $isViewer)
        <div class="card" id="requisitions">
            <h2>{{ $manages || $isViewer ? 'Requisitions' : 'My requisitions' }}</h2>
            @if ($requisitions->isEmpty())
                <p class="muted">No requisitions yet.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Job title</th><th>Department</th><th>Company</th><th>Hiring manager</th><th>Headcount</th><th>Hired</th><th>Candidates</th><th>Status</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($requisitions as $item)
                                <tr>
                                    <td>{{ $item->title }}</td>
                                    <td>{{ $item->department?->name ?? '—' }}</td>
                                    <td>{{ $item->company?->name ?? '—' }}</td>
                                    <td>{{ $item->hiringManager?->name ?? '—' }}</td>
                                    <td>{{ $item->headcount }}</td>
                                    <td>{{ $item->hired_count }}</td>
                                    <td>{{ $item->applications_count }}</td>
                                    <td><span class="pill {{ $item->statusPill() }}">{{ $item->statusLabel() }}</span></td>
                                    <td><a href="{{ route('hr.hiring.requisitions.show', $item) }}">Open</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @include('hr.performance._pager', ['rows' => $requisitions])
            @endif
        </div>
    @endif

    @if ($manages)
        <div class="card" id="candidates">
            <h2>Candidates</h2>
            <details class="hr-action" @if (old('email')) open @endif>
                <summary>Add a candidate</summary>
                <form method="POST" action="{{ route('hr.hiring.candidates.store') }}" enctype="multipart/form-data" style="margin-top:10px">
                    @csrf
                    <div class="fields">
                        <div class="field"><label for="cand-name">Name</label><input id="cand-name" name="name" required maxlength="160" value="{{ old('name') }}"></div>
                        <div class="field"><label for="cand-email">Email</label><input id="cand-email" type="email" name="email" required maxlength="191" value="{{ old('email') }}"></div>
                        <div class="field"><label for="cand-phone">Phone</label><input id="cand-phone" name="phone" maxlength="40" value="{{ old('phone') }}"></div>
                        <div class="field">
                            <label for="cand-source">Source</label>
                            <select id="cand-source" name="source" required>
                                @foreach (HrCandidate::SOURCES as $value => $label)
                                    <option value="{{ $value }}" @selected(old('source', 'direct') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            @include('hr.partials.person-picker', ['name' => 'referred_by', 'id' => 'cand-referrer', 'label' => 'Referred by (for a referral)', 'value' => old('referred_by'), 'valueName' => null, 'scope' => 'all', 'placeholder' => 'Nobody, or type a name'])
                        </div>
                        <div class="field">
                            <label for="cand-requisition">Put forward for</label>
                            <select id="cand-requisition" name="requisition_id">
                                <option value="">Not yet</option>
                                @foreach ($openRequisitions as $open)
                                    <option value="{{ $open->id }}" @selected((string) old('requisition_id') === (string) $open->id)>{{ $open->title }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field"><label for="cand-cv">CV (PDF or Word)</label><input id="cand-cv" type="file" name="cv" accept=".pdf,.doc,.docx"></div>
                    </div>
                    <button type="submit" class="primary">Add candidate</button>
                </form>
            </details>
            <form method="GET" action="{{ route('hr.hiring.index') }}#candidates" class="row" style="gap:6px;margin-top:10px">
                <label for="cand-search">Find a candidate</label>
                <input id="cand-search" name="q" value="{{ $search }}" maxlength="80" placeholder="Name or email">
                <button type="submit">Find</button>
            </form>
            @if ($candidates->isEmpty() && $search !== '')
                <p class="muted">No candidate matches.</p>
            @endif
            @if ($candidates->isNotEmpty())
                <div class="scroll" style="margin-top:10px">
                    <table>
                        <thead><tr><th>Name</th><th>Email</th><th>Source</th><th>Referred by</th><th>Applications</th></tr></thead>
                        <tbody>
                            @foreach ($candidates as $candidate)
                                <tr>
                                    <td>{{ $candidate->name }}</td>
                                    <td>{{ $candidate->email }}</td>
                                    <td>{{ $candidate->sourceLabel() }}</td>
                                    <td>{{ $candidate->referrer?->name ?? '—' }}</td>
                                    <td>
                                        @forelse ($candidate->applications as $application)
                                            <div><a href="{{ route('hr.hiring.applications.show', $application) }}">{{ $application->requisition?->title }}</a> <span class="pill {{ $application->stagePill() }}">{{ $application->stageLabel() }}</span></div>
                                        @empty
                                            <span class="muted">None</span>
                                        @endforelse
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @include('hr.performance._pager', ['rows' => $candidates])
            @endif
        </div>

        <div class="card" id="referrals">
            <h2>Referral rewards</h2>
            <p class="muted">{{ rtrim(rtrim(number_format($rules['rate'], 2), '0'), '.') }}% of the gross profit paid on the business the hire brings. Enter the amount once Finance has worked it out. A hire who leaves within {{ $rules['clawback_months'] }} months loses the referrer the reward.</p>
            @if ($rewards->isEmpty())
                <p class="muted">No referral rewards yet.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Referrer</th><th>Hire</th><th>Rate</th><th>Status</th><th>Warning</th><th>Update</th></tr></thead>
                        <tbody>
                            @foreach ($rewards as $reward)
                                @php $warning = $referrals->clawbackWarning($reward); @endphp
                                <tr>
                                    <td>{{ $reward->referrer?->name }}</td>
                                    <td>{{ $reward->hiredUser?->name ?? $reward->application?->candidate?->name }}</td>
                                    <td>{{ rtrim(rtrim((string) $reward->rate, '0'), '.') }}%</td>
                                    <td>{{ $reward->statusLabel() }}@if ($reward->amount !== null) · USD {{ number_format((float) $reward->amount, 2) }}@endif</td>
                                    <td>@if ($warning)<span class="pill pill-red">{{ $warning }}</span>@else — @endif</td>
                                    <td>
                                        <form method="POST" action="{{ route('hr.hiring.referrals.update', $reward) }}" class="row" style="gap:6px;flex-wrap:wrap">
                                            @csrf
                                            @method('PUT')
                                            <select name="status" aria-label="Status">
                                                @foreach (HrReferralReward::STATUSES as $value => $label)
                                                    <option value="{{ $value }}" @selected($reward->status === $value)>{{ $label }}</option>
                                                @endforeach
                                            </select>
                                            <x-hr.money-input name="amount" :value="$reward->amount" :currency="null" placeholder="Amount" aria-label="Amount" />
                                            <input name="note" maxlength="500" value="{{ $reward->note }}" placeholder="Note" aria-label="Note">
                                            <button type="submit">Save</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        @if ($managesGroup)
        <div class="card" id="settings">
            <h2>Offer letters and referral rules</h2>
            <details class="hr-action">
                <summary>Change the templates and rules</summary>
                <form method="POST" action="{{ route('hr.hiring.settings') }}" style="margin-top:10px">
                    @csrf
                    @method('PUT')
                    <p class="muted">Words in curly brackets are filled in from the offer: {name}, {designation}, {company}, {grade}, {start_date}, {currency}, {gross}, {basic}, {housing}, {transport}, {other}, {probation_months}, {notice}. Put what HR must write each time in [square brackets]; a letter is not issued while any are left.</p>
                    <div class="field">
                        <label for="tpl-default">Default template</label>
                        <textarea id="tpl-default" name="templates[default]" rows="24" maxlength="{{ \App\Hr\Hiring\Offers::MAX_LETTER }}" class="hrc-input" style="width:100%">{{ $templates['default'] ?? '' }}</textarea>
                    </div>
                    @foreach ($countries as $country)
                        <div class="field">
                            <label for="tpl-{{ $country }}">Template for {{ $country }} (leave empty to use the default)</label>
                            <textarea id="tpl-{{ $country }}" name="templates[{{ $country }}]" rows="8" maxlength="{{ \App\Hr\Hiring\Offers::MAX_LETTER }}" class="hrc-input" style="width:100%">{{ $templates[$country] ?? '' }}</textarea>
                        </div>
                    @endforeach
                    <div class="fields">
                        <div class="field"><label for="ref-rate">Referral reward, % of gross profit paid</label><input id="ref-rate" type="number" step="0.01" min="0" max="100" name="referral_rate" required value="{{ $rules['rate'] }}"></div>
                        <div class="field"><label for="ref-clawback">Claw back if the hire leaves within (months)</label><input id="ref-clawback" type="number" min="0" max="60" name="clawback_months" required value="{{ $rules['clawback_months'] }}"></div>
                    </div>
                    <button type="submit" class="primary">Save</button>
                </form>
            </details>
        </div>
        @endif
    @endif
</x-layouts.app>
