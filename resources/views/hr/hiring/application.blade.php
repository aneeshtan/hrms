@php
    use App\Hr\Hiring\Offers;
    use App\Models\EmployeePay;
    use App\Models\HrApplication;
    use App\Models\HrInterview;
    use App\Models\HrInterviewEvaluation;
    use App\Models\HrOffer;

    $me = auth()->id();
    $rangePill = ['inside' => 'pill-green', 'below' => 'pill-amber', 'above' => 'pill-red', 'none' => 'pill-gray'];
    $criteria = $requisition->criteriaList();
@endphp
<x-layouts.app :title="$candidate->name.' for '.$requisition->title">
    @include('hr.partials.nav')
    <p><a href="{{ route('hr.hiring.requisitions.show', $requisition) }}#candidates">← {{ $requisition->title }}</a></p>
    <h1>{{ $candidate->name }} <span class="pill {{ $application->stagePill() }}">{{ $application->stageLabel() }}</span></h1>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hiring.setup_url'))
        <div class="card" role="status">
            <p><strong>Send {{ $candidate->name }} this setup link yourself. It is shown only now and can be used once.</strong></p>
            <input readonly value="{{ session('hiring.setup_url') }}" aria-label="Setup link" style="width:100%">
        </div>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    <div class="card" id="candidate">
        <h2>Candidate</h2>
        <div class="scroll">
            <table>
                <tbody>
                    <tr><th scope="row">Email</th><td>{{ $candidate->email }}</td></tr>
                    <tr><th scope="row">Phone</th><td>{{ $candidate->phone ?? '—' }}</td></tr>
                    <tr><th scope="row">Source</th><td>{{ $candidate->sourceLabel() }}@if ($candidate->referrer) · referred by {{ $candidate->referrer->name }}@if ($referrerExcluded) <span class="pill pill-gray">No referral reward: HR or the hiring manager</span>@endif @endif</td></tr>
                    <tr><th scope="row">Requisition</th><td>{{ $requisition->title }} · hiring manager {{ $requisition->hiringManager?->name ?? '—' }}</td></tr>
                    @if ($canOpenCv)
                        <tr><th scope="row">CV</th><td>
                            @forelse ($candidate->cvs as $cv)
                                <div><a href="{{ route('documents.view', $cv) }}" target="_blank" rel="noopener">{{ $cv->original_name ?? 'CV' }}</a></div>
                            @empty
                                <span class="muted">No CV yet.</span>
                            @endforelse
                            @if ($manages)
                                <form method="POST" action="{{ route('hr.hiring.candidates.cv', $candidate) }}" enctype="multipart/form-data" class="row" style="gap:6px;flex-wrap:wrap;margin-top:6px">
                                    @csrf
                                    <input type="file" name="cv" required accept=".pdf,.doc,.docx" aria-label="CV file">
                                    <button type="submit">Add CV</button>
                                </form>
                            @endif
                        </td></tr>
                    @endif
                    @if ($seesAll)
                        <tr><th scope="row">Average score</th><td>{{ $average === null ? 'No evaluations yet' : number_format($average, 2).' / 5' }}</td></tr>
                    @endif
                    @if ($application->hiredUser)
                        <tr><th scope="row">Hired as</th><td>{{ $application->hiredUser->name }}</td></tr>
                    @endif
                </tbody>
            </table>
        </div>
    </div>

    @if ($seesAll)
        <div class="card" id="stage">
            <h2>Stage history</h2>
            <div class="scroll">
                <table>
                    <thead><tr><th>When</th><th>From</th><th>To</th><th>By</th><th>Note</th></tr></thead>
                    <tbody>
                        @foreach ($application->stages as $move)
                            <tr>
                                <td>{{ $move->created_at?->format('j M Y, H:i') }}</td>
                                <td>{{ $move->from_stage ? (HrApplication::STAGES[$move->from_stage] ?? $move->from_stage) : '—' }}</td>
                                <td>{{ HrApplication::STAGES[$move->to_stage] ?? $move->to_stage }}</td>
                                <td>{{ $move->changer?->name ?? '—' }}</td>
                                <td>{{ $move->note ?? '' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($manages && ! $application->isFinal())
                <form method="POST" action="{{ route('hr.hiring.applications.stage', $application) }}" class="row" style="gap:6px;flex-wrap:wrap;margin-top:12px">
                    @csrf
                    @method('PUT')
                    <select name="stage" aria-label="New stage">
                        @foreach (HrApplication::STAGES as $value => $label)
                            @continue($value === 'hired' || $value === $application->stage)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    <input name="note" maxlength="300" placeholder="Note (optional)" aria-label="Note">
                    <button type="submit">Move</button>
                </form>
            @endif
        </div>
    @endif

    <div class="card" id="interviews">
        <h2>Interviews</h2>
        @if ($interviews->isEmpty())
            <p class="muted">No interviews yet.</p>
        @endif
        @foreach ($interviews as $interview)
            @php
                $mine = $interview->evaluations->firstWhere('user_id', $me);
                $shown = $seesAll ? $interview->evaluations : $interview->evaluations->where('user_id', $me);
            @endphp
            <div style="margin-bottom:14px">
                <h3>{{ $interview->modeLabel() }} interview on {{ $interview->scheduled_at->format('j M Y, H:i') }}@if ($interview->location) · {{ $interview->location }}@endif</h3>
                <div class="scroll">
                    <table>
                        <thead><tr><th>Interviewer</th>@foreach ($criteria as $criterion)<th>{{ $criterion }}</th>@endforeach<th>Average</th><th>Recommendation</th><th>Comments</th></tr></thead>
                        <tbody>
                            @foreach ($shown as $evaluation)
                                <tr>
                                    <td>{{ $evaluation->user?->name }}</td>
                                    @foreach ($criteria as $criterion)<td>{{ $evaluation->ratings[$criterion] ?? '—' }}</td>@endforeach
                                    <td>{{ $evaluation->average() === null ? '—' : number_format($evaluation->average(), 2) }}</td>
                                    <td>{{ $evaluation->recommendation ? HrInterviewEvaluation::RECOMMENDATIONS[$evaluation->recommendation] : ($evaluation->submitted_at ? '' : 'Not filled in yet') }}</td>
                                    <td><div style="white-space:pre-line">{{ $evaluation->comments }}</div></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($mine)
                    <details class="hr-action" @if (! $mine->submitted_at) open @endif>
                        <summary>{{ $mine->submitted_at ? 'Change my evaluation' : 'Fill in my evaluation' }}</summary>
                        <form method="POST" action="{{ route('hr.hiring.interviews.evaluate', $interview) }}" style="margin-top:10px">
                            @csrf
                            @method('PUT')
                            <div class="fields">
                                @foreach ($criteria as $index => $criterion)
                                    <div class="field">
                                        <label for="rate-{{ $interview->id }}-{{ $index }}">{{ $criterion }} (1 to 5)</label>
                                        <select id="rate-{{ $interview->id }}-{{ $index }}" name="ratings[{{ $criterion }}]" required>
                                            <option value="">Choose…</option>
                                            @for ($score = 1; $score <= 5; $score++)
                                                <option value="{{ $score }}" @selected((int) ($mine->ratings[$criterion] ?? 0) === $score)>{{ $score }}</option>
                                            @endfor
                                        </select>
                                    </div>
                                @endforeach
                                <div class="field">
                                    <label for="rec-{{ $interview->id }}">Recommendation</label>
                                    <select id="rec-{{ $interview->id }}" name="recommendation" required>
                                        <option value="">Choose…</option>
                                        @foreach (HrInterviewEvaluation::RECOMMENDATIONS as $value => $label)
                                            <option value="{{ $value }}" @selected($mine->recommendation === $value)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                            <div class="field">
                                <label for="comments-{{ $interview->id }}">Comments</label>
                                <textarea id="comments-{{ $interview->id }}" name="comments" rows="3" maxlength="3000" class="hrc-input" style="width:100%">{{ $mine->comments }}</textarea>
                            </div>
                            <button type="submit" class="primary">Save my evaluation</button>
                        </form>
                    </details>
                @endif
            </div>
        @endforeach

        @if ($manages && ! $application->isFinal())
            <details class="hr-action" @if (old('scheduled_at')) open @endif>
                <summary>Schedule an interview</summary>
                <form method="POST" action="{{ route('hr.hiring.interviews.store', $application) }}" style="margin-top:10px">
                    @csrf
                    <div class="fields">
                        <div class="field"><label for="int-when">Date and time</label><input id="int-when" type="datetime-local" name="scheduled_at" required value="{{ old('scheduled_at') }}"></div>
                        <div class="field">
                            <label for="int-mode">Mode</label>
                            <select id="int-mode" name="mode" required>
                                @foreach (HrInterview::MODES as $value => $label)
                                    <option value="{{ $value }}" @selected(old('mode') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field"><label for="int-location">Place or link</label><input id="int-location" name="location" maxlength="200" value="{{ old('location') }}"></div>
                        <div class="field">
                            <label for="int-panel">Interviewers</label>
                            <select id="int-panel" name="interviewers[]" multiple required size="5">
                                @foreach ($staff as $person)
                                    <option value="{{ $person->id }}" @selected(in_array((string) $person->id, (array) old('interviewers', []), true))>{{ $person->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <button type="submit" class="primary">Schedule</button>
                </form>
            </details>
        @endif
    </div>

    @if ($manages)
        <div class="card" id="offers">
            <h2>Offers</h2>
            @foreach ($offers as $offer)
                @php $check = $offerChecks[$offer->id]; @endphp
                <div style="margin-bottom:16px">
                    <h3>{{ $offer->designation }} from {{ $offer->start_on->format('j M Y') }} <span class="pill {{ $offer->statusPill() }}">{{ $offer->statusLabel() }}</span></h3>
                    <div class="scroll">
                        <table>
                            <tbody>
                                <tr><th scope="row">Company and grade</th><td>{{ $offer->company?->name ?? '—' }} · {{ $offer->grade ? $offer->grade->code.' '.$offer->grade->name : 'No grade' }}</td></tr>
                                <tr><th scope="row">Probation and notice</th><td>{{ $offer->probation_months }} months probation · {{ $offer->notice_months }} {{ $offer->notice_months === 1 ? 'month' : 'months' }} notice</td></tr>
                                @if ($offerPay[$offer->id])
                                    @foreach (EmployeePay::PARTS as $part => $label)
                                        <tr><th scope="row">{{ $label }}</th><td>{{ $offer->currency }} {{ number_format((float) $offer->{$part}, 2) }}</td></tr>
                                    @endforeach
                                    <tr><th scope="row">Monthly total</th><td><strong>{{ $offer->currency }} {{ number_format($offer->gross(), 2) }}</strong></td></tr>
                                    <tr><th scope="row">Salary range</th><td><span class="pill {{ $rangePill[$check['status']] ?? 'pill-gray' }}">{{ $check['text'] }}</span></td></tr>
                                @else
                                    <tr><th scope="row">Pay</th><td class="muted">Offer amounts are kept by HR whose access includes pay.</td></tr>
                                @endif
                                <tr><th scope="row">Prepared by</th><td>{{ $offer->preparer?->name ?? 'HR' }}@if ($offer->approver) · approved by {{ $offer->approver->name }}@endif</td></tr>
                                @if ($offer->answer_note)<tr><th scope="row">Note</th><td>{{ $offer->answer_note }}</td></tr>@endif
                            </tbody>
                        </table>
                    </div>

                    @if ($offer->status === HrOffer::DRAFT && $offerPay[$offer->id])
                        @if (! $offerMayApprove[$offer->id])
                            <p class="muted">{{ Offers::secondPersonReason($offer, $check) }}, so someone else in HR, or an administrator, approves it.</p>
                        @else
                            <form method="POST" action="{{ route('hr.hiring.offers.update', $offer) }}" style="display:inline">
                                @csrf
                                @method('PUT')
                                <button type="submit" name="action" value="approve" class="primary">Approve the offer</button>
                            </form>
                        @endif
                    @endif

                    @if ($offer->status === HrOffer::APPROVED && $offerPay[$offer->id])
                        <form method="POST" action="{{ route('hr.hiring.offers.update', $offer) }}" data-confirm="Issue the offer letter? Its text cannot be changed afterwards.">
                            @csrf
                            @method('PUT')
                            <div class="field">
                                <label for="letter-{{ $offer->id }}">Offer letter. Fill in or remove everything in curly or square brackets.</label>
                                <textarea id="letter-{{ $offer->id }}" name="body" rows="24" maxlength="{{ \App\Hr\Hiring\Offers::MAX_LETTER }}" class="hrc-input" style="width:100%">{{ old('body', $drafts[$offer->id] ?? '') }}</textarea>
                            </div>
                            <button type="submit" name="action" value="send" class="primary">Issue the letter</button>
                        </form>
                    @endif

                    @if ($offer->letter_body !== null && $offerPay[$offer->id])
                        <p><a href="{{ route('hr.hiring.offers.download', $offer) }}">Download the offer letter</a></p>
                    @endif

                    @if (in_array($offer->status, [HrOffer::DRAFT, HrOffer::APPROVED, HrOffer::SENT], true))
                        <form method="POST" action="{{ route('hr.hiring.offers.update', $offer) }}" class="row" style="gap:6px;flex-wrap:wrap;margin-top:8px">
                            @csrf
                            @method('PUT')
                            <input name="note" maxlength="300" placeholder="Note (optional)" aria-label="Note">
                            @if ($offer->status === HrOffer::SENT)
                                <button type="submit" name="action" value="accept" class="primary">Candidate accepted</button>
                                <button type="submit" name="action" value="decline">Candidate declined</button>
                            @endif
                            <button type="submit" name="action" value="withdraw">Withdraw the offer</button>
                        </form>
                    @endif
                </div>
            @endforeach

            @if (! $seesNewOfferPay && ! $application->isFinal())
                <p class="muted">Offer amounts are kept by HR whose access includes pay.</p>
            @elseif (! $application->isFinal() && $offers->whereIn('status', [HrOffer::DRAFT, HrOffer::APPROVED, HrOffer::SENT])->isEmpty())
                <details class="hr-action" @if (old('designation')) open @endif>
                    <summary>Prepare an offer</summary>
                    <form method="POST" action="{{ route('hr.hiring.offers.store', $application) }}" style="margin-top:10px">
                        @csrf
                        <div class="fields">
                            <div class="field">
                                <label for="offer-company">Company (its currency is used)</label>
                                <select id="offer-company" name="company_id">
                                    <option value="">None</option>
                                    @foreach ($companies as $company)
                                        <option value="{{ $company->id }}" @selected((string) old('company_id', $offerDefaults['company_id']) === (string) $company->id)>{{ $company->name }} ({{ $company->currency }})</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="field">
                                <label for="offer-grade">Grade</label>
                                <select id="offer-grade" name="grade_id">
                                    <option value="">None</option>
                                    @foreach ($grades as $grade)
                                        <option value="{{ $grade->id }}" @selected((string) old('grade_id', $offerDefaults['grade_id']) === (string) $grade->id)>{{ $grade->code }} · {{ $grade->name }} ({{ $grade->notice_months }} months notice)</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="field"><label for="offer-designation">Designation</label><input id="offer-designation" name="designation" required maxlength="160" value="{{ old('designation', $offerDefaults['designation']) }}"></div>
                            <div class="field"><label for="offer-start">Start date</label><input id="offer-start" type="date" name="start_on" required value="{{ old('start_on', $offerDefaults['start_on']) }}"></div>
                            <div class="field"><label for="offer-probation">Probation (months)</label><input id="offer-probation" type="number" min="0" max="12" name="probation_months" required value="{{ old('probation_months', $offerDefaults['probation_months']) }}"></div>
                            <div class="field"><label for="offer-notice">Notice (months; empty for the grade's)</label><input id="offer-notice" type="number" min="0" max="12" name="notice_months" value="{{ old('notice_months') }}" placeholder="{{ $offerDefaults['notice_months'] }}"></div>
                            @foreach (EmployeePay::PARTS as $part => $label)
                                <div class="field"><label for="offer-{{ $part }}">{{ $label }}, monthly</label><x-hr.money-input id="offer-{{ $part }}" name="{{ $part }}" :value="old($part)" :currency="null" :required="$part === 'basic'" /></div>
                            @endforeach
                        </div>
                        <p class="muted">The total is checked against the salary range of the company and grade. An offer above the maximum, or one that cannot be checked (no grade, no approved range, or a range in another currency), needs someone else in HR, or an administrator, to approve it.</p>
                        <button type="submit" class="primary">Prepare offer</button>
                    </form>
                </details>
            @endif
        </div>

        @if ($acceptedOffer && $application->stage !== 'hired' && ! $offerPay->get($acceptedOffer->id, false))
            <div class="card" id="onboarding">
                <h2>Start onboarding</h2>
                <p class="muted">Onboarding records the joining pay from the offer, so HR whose access includes pay starts it.</p>
            </div>
        @elseif ($acceptedOffer && $application->stage !== 'hired' && $existingElsewhere)
            <div class="card" id="onboarding">
                <h2>Start onboarding</h2>
                <p class="muted">{{ \App\Hr\Hiring\Onboarding::EXISTING_ACCOUNT_ELSEWHERE }}</p>
            </div>
        @elseif ($acceptedOffer && $application->stage !== 'hired')
            <div class="card" id="onboarding">
                <h2>Start onboarding</h2>
                <form method="POST" action="{{ route('hr.hiring.applications.onboard', $application) }}" data-confirm="Start onboarding for {{ $candidate->name }}? The employee file, pay and checklist are filled from the accepted offer.">
                    @csrf
                    @if ($existingAccount)
                        <p>{{ $candidate->email }} already has an account: <strong>{{ $existingAccount->name }}</strong>. Check this is the person you are hiring; if not, correct the candidate's email first.</p>
                        @if ($hireFromElsewhere)
                            <p>{{ $existingAccount->name }} works in another part of the group, so their file and pay are not changed now. The move to this role, with the pay from the offer, is prepared as a movement from {{ $acceptedOffer->start_on->format('j M Y') }} that HR who looks after them where they are now, or an administrator, approves on the Movements page.</p>
                        @elseif ($existingIsEmployee)
                            <p>{{ $existingAccount->name }} already works here, so their file and pay are not changed now. The move to this role, with the pay from the offer, is prepared as a movement from {{ $acceptedOffer->start_on->format('j M Y') }} that someone else in HR, or an administrator, approves on the Movements page.</p>
                        @endif
                        <p><label><input type="checkbox" name="confirm_account" value="{{ $existingAccount->id }}" required> This is {{ $existingAccount->name }}, an existing account</label></p>
                    @else
                        <p>No account has the email {{ $candidate->email }}, so one is created the way the Staff accounts page does it. No email is sent: you get a one-time setup link to pass on.</p>
                        <div class="field">
                            <label for="onboard-role">Role of the new account</label>
                            <select id="onboard-role" name="role" required>
                                <option value="">Choose…</option>
                                @foreach ($roles as $role)
                                    <option value="{{ $role->value }}" @selected(old('role') === $role->value)>{{ $role->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    @unless ($existingIsEmployee)
                        <p class="muted">Company, grade and designation, joining date {{ $acceptedOffer->start_on->format('j M Y') }}, probation to {{ $acceptedOffer->start_on->addMonths($acceptedOffer->probation_months)->format('j M Y') }}, pay from the start date, reporting to {{ $requisition->hiringManager?->name ?? 'nobody' }}, and the onboarding checklist.</p>
                    @endunless
                    <button type="submit" class="primary">Start onboarding</button>
                </form>
            </div>
        @endif

        @if ($application->referralReward)
            <div class="card" id="referral">
                <h2>Referral reward</h2>
                <p>{{ $application->referralReward->referrer?->name }}: {{ rtrim(rtrim((string) $application->referralReward->rate, '0'), '.') }}% of the gross profit paid · {{ $application->referralReward->statusLabel() }}. <a href="{{ route('hr.hiring.index') }}#referrals">Update it on the Hiring page</a>.</p>
            </div>
        @endif
    @endif
</x-layouts.app>
