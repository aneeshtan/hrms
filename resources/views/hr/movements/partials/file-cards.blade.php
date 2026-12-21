{{-- Added to the staff file page: the extra fields HR defined, the changes a person asks HR to make to their own
     file, and the career history read from applied movements. Expects $person, $file, $own, $manages, $seesAll. --}}
@php
    use App\Hr\Movements\ChangeRequests;
    use App\Hr\Movements\CustomFields;
    use App\Hr\Movements\History;
    use App\Models\EmployeeChangeRequest;
    use App\Models\EmployeeProfile;

    $customValues = app(CustomFields::class)->shownTo(auth()->user(), $person);
    $career = app(History::class)->timeline($person, $seesAll);
    $ownRequests = $own ? app(ChangeRequests::class)->waitingOf($person) : collect();
    $asksFor = $own ? app(ChangeRequests::class)->kindsFor($person) : [];
    $goesTo = $own ? app(ChangeRequests::class)->goesTo($person) : 'HR';
    $sendTo = $goesTo === 'HR' ? 'Send to HR' : 'Send for approval';
@endphp

@if ($customValues !== [])
    <div class="card" id="more-details">
        <h2>More details</h2>
        <p class="meta">Details kept for the country or company {{ $own ? 'you are' : $person->name.' is' }} employed in.@if ($manages) The fields are set up on <a href="{{ route('hr.movements.index') }}#custom-fields">Movements</a>.@elseif ($own) Ask HR to correct them.@endif</p>
        <div class="scroll">
            <table>
                <tbody>
                    @foreach ($customValues as $item)
                        <tr>
                            <th scope="row">{{ $item['field']->label }}@if ($item['field']->is_sensitive) <span class="pill pill-gray">Private</span>@endif</th>
                            <td>{{ $item['value'] === null ? '—' : ($item['field']->type === 'date' ? \Carbon\CarbonImmutable::parse($item['value'])->format('j M Y') : $item['value']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($keeps)
            <details class="hr-action">
                <summary>Change these details</summary>
                <form method="POST" action="{{ route('hr.people.custom-values', $person) }}">
                    @csrf @method('PUT')
                    <div class="fields">
                        @foreach ($customValues as $item)
                            @php $field = $item['field']; @endphp
                            <div class="field">
                                <label for="cv-{{ $field->id }}">{{ $field->label }}{{ $field->is_required ? '' : ' (optional)' }}</label>
                                @if ($field->type === 'choice')
                                    <select id="cv-{{ $field->id }}" name="values[{{ $field->id }}]" @required($field->is_required)>
                                        <option value="">Not recorded</option>
                                        @foreach ($field->options ?? [] as $option)
                                            <option value="{{ $option }}" @selected($item['value'] === $option)>{{ $option }}</option>
                                        @endforeach
                                    </select>
                                @else
                                    <input id="cv-{{ $field->id }}" name="values[{{ $field->id }}]" type="{{ ['number' => 'number', 'date' => 'date'][$field->type] ?? 'text' }}" @if ($field->type === 'number') step="any" @endif maxlength="200" autocomplete="off" value="{{ $item['value'] }}" @required($field->is_required)>
                                @endif
                            </div>
                        @endforeach
                    </div>
                    <button type="submit" class="primary">Save details</button>
                </form>
            </details>
        @endif
    </div>
@endif

@if ($own && (! $keeps || $ownRequests->isNotEmpty()))
    <div class="card" id="change-requests">
        <h2>{{ $goesTo === 'HR' ? 'Ask HR to change your details' : 'Ask for a change to your file' }}</h2>
        <p class="meta">Your personal phone and emergency contact you change yourself on <a href="{{ route('hr.index') }}">HR Centre</a>. The details below change on your file once {{ $goesTo }} approves what you send.</p>
        @foreach ($ownRequests as $changeRequest)
            <p>
                <span class="pill pill-amber">Waiting for {{ $goesTo }}</span>
                {{ EmployeeChangeRequest::KINDS[$changeRequest->kind] ?? $changeRequest->kind }}, sent on {{ $changeRequest->created_at->format('j M Y') }}:
                @foreach (app(ChangeRequests::class)->lines($changeRequest) as $line){{ $line['label'] }} {{ $line['value'] }}@if (! $loop->last), @endif @endforeach
            </p>
            <form method="POST" action="{{ route('hr.change-requests.decide', $changeRequest) }}" data-confirm="Withdraw this request?">
                @csrf @method('PUT')
                <input type="hidden" name="action" value="withdraw">
                <button type="submit">Withdraw request</button>
            </form>
        @endforeach
        <details class="hr-action">
            <summary>Personal and contact details</summary>
            <form method="POST" action="{{ route('hr.people.change-requests.store', $person) }}">
                @csrf
                <input type="hidden" name="kind" value="personal">
                <div class="fields">
                    <div class="field"><label for="cr-email">Work email</label><input id="cr-email" name="work_email" type="email" maxlength="160" value="{{ old('work_email', $file?->work_email) }}"></div>
                    <div class="field">
                        <label for="cr-marital">Marital status</label>
                        <select id="cr-marital" name="marital_status">
                            <option value="">Not recorded</option>
                            @foreach (EmployeeProfile::MARITAL_STATUSES as $value => $label)
                                <option value="{{ $value }}" @selected(old('marital_status', $file?->marital_status) === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field"><label for="cr-nationality">Nationality</label>@include('hr.partials.nationality', ['id' => 'cr-nationality', 'current' => old('nationality', $file?->nationality)])</div>
                    <div class="field"><label for="cr-dob">Date of birth</label><input id="cr-dob" name="date_of_birth" type="date" value="{{ old('date_of_birth', $file?->date_of_birth?->toDateString()) }}"></div>
                    <div class="field">
                        <label for="cr-gender">Gender</label>
                        <select id="cr-gender" name="gender">
                            <option value="">Not recorded</option>
                            @foreach (EmployeeProfile::GENDERS as $value => $label)
                                <option value="{{ $value }}" @selected(old('gender', $file?->gender) === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <button type="submit" class="primary">{{ $sendTo }}</button>
            </form>
        </details>
        <details class="hr-action">
            <summary>Bank details</summary>
            <form method="POST" action="{{ route('hr.people.change-requests.store', $person) }}">
                @csrf
                <input type="hidden" name="kind" value="bank">
                <div class="fields">
                    <div class="field"><label for="cr-bank-name">Bank</label><input id="cr-bank-name" name="bank_name" maxlength="120" autocomplete="off" value="{{ old('bank_name', $file?->bank_name) }}" required></div>
                    <div class="field"><label for="cr-bank-account">IBAN or account number</label><input id="cr-bank-account" name="bank_account" maxlength="60" autocomplete="off" value="{{ old('bank_account', $file?->bank_account) }}" required></div>
                </div>
                <button type="submit" class="primary">{{ $sendTo }}</button>
            </form>
        </details>
        @if (in_array('job', $asksFor, true))
        <details class="hr-action">
            <summary>Job and employment details</summary>
            <form method="POST" action="{{ route('hr.people.change-requests.store', $person) }}">
                @csrf
                <input type="hidden" name="kind" value="job">
                <div class="fields">
                    <div class="field">
                        <label for="cr-company">Company or branch</label>
                        <select id="cr-company" name="company_id">
                            <option value="">Not placed</option>
                            @foreach ($companies as $option)@continue($option->id !== $file?->company_id && (! $option->is_active || ! $option->isConfirmed()))<option value="{{ $option->id }}" @selected((int) old('company_id', $file?->company_id) === $option->id)>{{ $option->name }}</option>@endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="cr-grade">Grade</label>
                        <select id="cr-grade" name="grade_id">
                            <option value="">No grade</option>
                            @foreach ($grades as $option)@continue($option->id !== $file?->grade_id && ! $option->is_active)<option value="{{ $option->id }}" @selected((int) old('grade_id', $file?->grade_id) === $option->id)>{{ $option->code.' · '.$option->name }}</option>@endforeach
                        </select>
                    </div>
                    <div class="field"><label for="cr-designation">Designation</label><input id="cr-designation" name="designation" maxlength="120" value="{{ old('designation', $file?->designation) }}"></div>
                    <div class="field">
                        <label for="cr-type">Employment type</label>
                        <select id="cr-type" name="employment_type" required>
                            @foreach (EmployeeProfile::EMPLOYMENT_TYPES as $value => $label)<option value="{{ $value }}" @selected(old('employment_type', $file?->employment_type ?? 'employee') === $value)>{{ $label }}</option>@endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="cr-cost-centre">Cost centre</label>
                        <select id="cr-cost-centre" name="cost_centre_id">
                            <option value="">None</option>
                            @foreach ($costCentres as $option)@continue($option->id !== $file?->cost_centre_id && ! $option->is_active)<option value="{{ $option->id }}" @selected((int) old('cost_centre_id', $file?->cost_centre_id) === $option->id)>{{ $option->code.' · '.$option->name }}</option>@endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="cr-dotted">Also answers to</label>
                        <select id="cr-dotted" name="dotted_line_id">
                            <option value="">Nobody</option>
                            @foreach ($staff as $option)<option value="{{ $option->id }}" @selected((int) old('dotted_line_id', $file?->dotted_line_id) === $option->id)>{{ $option->name }}</option>@endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="cr-partner">HR partner</label>
                        <select id="cr-partner" name="hr_partner_id">
                            <option value="">Nobody</option>
                            @foreach ($staff as $option)<option value="{{ $option->id }}" @selected((int) old('hr_partner_id', $file?->hr_partner_id) === $option->id)>{{ $option->name }}</option>@endforeach
                        </select>
                    </div>
                    <div class="field"><label for="cr-no">Employee no.</label><input id="cr-no" name="employee_no" maxlength="20" autocomplete="off" value="{{ old('employee_no', $file?->employee_no) }}"></div>
                    <div class="field"><label for="cr-joined">Joined on</label><input id="cr-joined" name="joined_on" type="date" value="{{ old('joined_on', $file?->joined_on?->toDateString()) }}"></div>
                    <div class="field"><label for="cr-probation">Probation ends on</label><input id="cr-probation" name="probation_ends_on" type="date" value="{{ old('probation_ends_on', $file?->probation_ends_on?->toDateString()) }}"></div>
                    <div class="field"><label for="cr-annual">Annual leave days (blank = the usual number)</label><input id="cr-annual" name="annual_leave_days" type="number" min="0" max="99" step="0.5" value="{{ old('annual_leave_days', $file?->annual_leave_days) }}"></div>
                </div>
                <button type="submit" class="primary">{{ $sendTo }}</button>
            </form>
        </details>
        @endif
        @if (in_array('pay', $asksFor, true))
        <details class="hr-action">
            <summary>Pay</summary>
            <form method="POST" action="{{ route('hr.people.change-requests.store', $person) }}">
                @csrf
                <input type="hidden" name="kind" value="pay">
                <p class="meta">Whoever approves this sees the pay you enter.</p>
                <div class="fields">
                    <div class="field"><label for="cr-pay-from">From</label><input id="cr-pay-from" name="effective_on" type="date" value="{{ old('effective_on', $today->toDateString()) }}" required></div>
                    <div class="field"><label for="cr-pay-currency">Currency, three-letter code</label><input id="cr-pay-currency" name="currency" minlength="3" maxlength="3" value="{{ old('currency', $currentPay?->currency ?? $file?->company?->currency ?? 'USD') }}" required></div>
                    @foreach (\App\Models\EmployeePay::PARTS as $part => $label)
                        <div class="field"><label for="cr-pay-{{ $part }}">{{ $label }}, a month</label><x-hr.money-input id="cr-pay-{{ $part }}" name="{{ $part }}" :value="old($part, $currentPay?->{$part})" :currency="null" currency-from="#cr-pay-currency" :required="$part === 'basic'" /></div>
                    @endforeach
                    <div class="field"><label for="cr-pay-reason">What for</label><input id="cr-pay-reason" name="reason" maxlength="200" placeholder="Yearly review, promotion…" value="{{ old('reason') }}" required></div>
                </div>
                <button type="submit" class="primary">{{ $sendTo }}</button>
            </form>
        </details>
        @endif
    </div>
@endif

<div class="card" id="career">
    <h2>Career history</h2>
    @forelse ($career as $row)
        @include('hr.movements.partials.movement', ['row' => $row, 'showPerson' => false])
        @unless ($loop->last)<hr>@endunless
    @empty
        <p class="muted">No movements are recorded{{ $manages ? '. Prepare one on Movements' : '' }}.</p>
    @endforelse
    @if ($manages && ! $own)
        <p><a href="{{ route('hr.movements.index', ['member' => $person->id]) }}#raise">Prepare a movement for {{ $person->name }}</a></p>
    @endif
</div>
