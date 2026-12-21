@php
    use App\Models\EmployeeDependant;
    use App\Models\EmployeePay;
    use App\Models\EmployeeProfile;
    use App\Models\HrCompany;

    $money = fn (float $amount, string $currency): string => ($currency === 'USD' ? '$' : $currency.' ').number_format($amount, 2);
    $company = $file?->company;
    $grade = $file?->grade;
    $employmentType = $file?->employment_type ?? 'employee';
    $payCurrency = $currentPay?->currency ?? $company?->currency ?? 'USD';
    $shown = fn (?string $value): string => $value === null || $value === '' ? '—' : $value;
@endphp
<x-layouts.app title="{{ $own ? 'My file' : $person->name.': staff file' }}">
    @include('hr.partials.nav')
    <header class="hr-head">
        <div>
    <h1>{{ $own ? 'My file' : $person->name }}</h1>
    <p class="muted">
        {{ $own ? 'What the company holds about you.' : 'Staff file.' }}
        {{ $file?->employee_no ? 'Employee no. '.$file->employee_no.'.' : 'No employee number yet.' }}
        @if ($manages)
            Leave, checklists and leaving are kept on <a href="{{ route('hr.index') }}#person-{{ $person->id }}">HR Centre</a>.
        @elseif ($own)
            To correct anything other than your dependants, ask HR. <a href="{{ route('hr.index') }}">Back to HR Centre</a>.
        @else
            <a href="{{ route('hr.index') }}">Back to HR Centre</a>.
        @endif
    </p>
        </div>
        @if ($own) @include('hr.partials.me') @endif
    </header>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    @if ($own && $keeps)
        <p class="card" role="note"><strong>You can update your own file until HR Centre is open to everyone.</strong> After that, you ask for a change here and your manager approves it.</p>
    @endif

    @if ($employmentType === 'consultant')
        <p class="card" role="note"><span class="pill pill-amber">Consultant</span> {{ $own ? 'You are' : $person->name.' is' }} engaged as a consultant, so leave, medical cover, visa and gratuity do not apply.</p>
    @endif

    <div class="card" id="organisation">
        <h2>Organisation</h2>
        <div class="scroll">
            <table>
                <tbody>
                    <tr><th scope="row">Company</th><td>{{ $company ? $company->name.' ('.$company->country.($company->city ? ', '.$company->city : '').')' : '—' }}</td></tr>
                    <tr><th scope="row">Grade</th><td>{{ $grade ? $grade->code.' · '.$grade->name : '—' }}</td></tr>
                    <tr><th scope="row">Job title (designation)</th><td>{{ $shown($file?->designation) }}</td></tr>
                    <tr><th scope="row">Employment type</th><td>{{ EmployeeProfile::EMPLOYMENT_TYPES[$employmentType] ?? $employmentType }}</td></tr>
                    <tr><th scope="row">Cost centre</th><td>{{ $file?->costCentre ? $file->costCentre->code.' · '.$file->costCentre->name : '—' }}</td></tr>
                    <tr><th scope="row">Department</th><td>{{ $person->department?->name ?? '—' }}</td></tr>
                    <tr><th scope="row">Reports to</th><td>{{ $person->reportsTo?->name ?? '—' }}</td></tr>
                    <tr><th scope="row">Also answers to</th><td>{{ $file?->dottedLine?->name ?? '—' }}</td></tr>
                    <tr><th scope="row">HR partner</th><td>{{ $file?->hrPartner?->name ?? '—' }}</td></tr>
                    <tr><th scope="row">Notice period</th><td>{{ $noticeMonths }} {{ $noticeMonths === 1 ? 'month' : 'months' }}</td></tr>
                </tbody>
            </table>
        </div>

        @if ($keeps)
            <details class="hr-action" @if (! $company) open @endif>
                <summary>Change {{ $person->name }}'s place in the organisation</summary>
                <form method="POST" action="{{ route('hr.people.file.organisation', $person) }}">
                    @csrf @method('PUT')
                    <div class="fields">
                        <div class="field">
                            <label for="org-company">Company or branch</label>
                            <select id="org-company" name="company_id">
                                <option value="">Not placed</option>
                                @foreach ($companies as $option)
                                    @continue($option->id !== $file?->company_id && (! $option->is_active || ! $option->isConfirmed()))
                                    <option value="{{ $option->id }}" @selected($file?->company_id === $option->id)>{{ $option->name }} ({{ $option->country }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="org-grade">Grade</label>
                            <select id="org-grade" name="grade_id">
                                <option value="">No grade</option>
                                @foreach ($grades as $option)
                                    @continue($option->id !== $file?->grade_id && ! $option->is_active)
                                    <option value="{{ $option->id }}" @selected($file?->grade_id === $option->id)>{{ $option->code }} · {{ $option->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field"><label for="org-designation">Job title (designation)</label><input id="org-designation" name="designation" maxlength="120" value="{{ old('designation', $file?->designation) }}"></div>
                        <div class="field">
                            <label for="org-type">Employment type</label>
                            <select id="org-type" name="employment_type" required>
                                @foreach (EmployeeProfile::EMPLOYMENT_TYPES as $value => $label)
                                    <option value="{{ $value }}" @selected($employmentType === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="org-cost-centre">Cost centre</label>
                            <select id="org-cost-centre" name="cost_centre_id">
                                <option value="">None</option>
                                @foreach ($costCentres as $option)
                                    @continue($option->id !== $file?->cost_centre_id && ! $option->is_active)
                                    <option value="{{ $option->id }}" @selected($file?->cost_centre_id === $option->id)>{{ $option->code }} · {{ $option->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="org-department">Department</label>
                            <select id="org-department" name="department_id">
                                <option value="">No department</option>
                                @foreach ($departments as $option)
                                    <option value="{{ $option->id }}" @selected((int) old('department_id', $person->department_id) === $option->id)>{{ $option->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="org-manager">Reports to</label>
                            <select id="org-manager" name="reports_to_id">
                                <option value="">Nobody</option>
                                @foreach ($managers as $option)
                                    <option value="{{ $option->id }}" @selected((int) old('reports_to_id', $person->reports_to_id) === $option->id)>{{ $option->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="org-dotted">Also answers to</label>
                            <select id="org-dotted" name="dotted_line_id">
                                <option value="">Nobody</option>
                                @foreach ($staff as $option)
                                    <option value="{{ $option->id }}" @selected($file?->dotted_line_id === $option->id)>{{ $option->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="org-partner">HR partner</label>
                            <select id="org-partner" name="hr_partner_id">
                                <option value="">Nobody</option>
                                @if ($file?->hr_partner_id && ! $hrPartners->contains('id', $file->hr_partner_id))
                                    <option value="{{ $file->hr_partner_id }}" selected>{{ $file->hrPartner?->name ?? 'Current HR partner' }}</option>
                                @endif
                                @foreach ($hrPartners as $option)
                                    <option value="{{ $option->id }}" @selected($file?->hr_partner_id === $option->id)>{{ $option->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <button type="submit" class="primary">Save organisation</button>
                    @if (! $file?->employee_no)
                        <span class="meta">Placing them in a company gives them its next employee number.</span>
                    @endif
                    @if ($companies->isEmpty())
                        <span class="meta">There are no companies yet. Add them on <a href="{{ route('hr.organisation.index') }}">Organisation</a>.</span>
                    @endif
                </form>
            </details>
        @endif
    </div>

    <div class="card" id="employment">
        <h2>Employment</h2>
        <div class="scroll">
            <table>
                <tbody>
                    <tr><th scope="row">Employee no.</th><td>{{ $shown($file?->employee_no) }}</td></tr>
                    <tr><th scope="row">Joined on</th><td>{{ $file?->joined_on?->format('j M Y') ?? '—' }}</td></tr>
                    <tr><th scope="row">Probation ends on</th><td>{{ $file?->probation_ends_on?->format('j M Y') ?? '—' }}</td></tr>
                    <tr><th scope="row">Probation outcome</th><td>{{ EmployeeProfile::PROBATION_OUTCOMES[$file?->probation_outcome] ?? 'Not decided' }}</td></tr>
                    <tr><th scope="row">Annual leave days</th><td>{{ $file?->annual_leave_days !== null ? rtrim(rtrim(number_format((float) $file->annual_leave_days, 1), '0'), '.') : 'Company default' }}</td></tr>
                    <tr><th scope="row">Onboarding buddy</th><td>{{ $buddyName ?? '—' }}</td></tr>
                </tbody>
            </table>
        </div>
        @if ($keeps)
            <details class="hr-action" @if (! $file?->joined_on) open @endif>
                <summary>Change employment details</summary>
                <form method="POST" action="{{ route('hr.people.update', $person) }}">
                    @csrf @method('PUT')
                    <input type="hidden" name="back" value="file">
                    <div class="fields">
                        <div class="field"><label for="emp-no">Employee no.</label><input id="emp-no" name="employee_no" maxlength="20" autocomplete="off" value="{{ old('employee_no', $file?->employee_no) }}"></div>
                        <div class="field"><label for="emp-join">Joined on</label><input id="emp-join" name="joined_on" type="date" value="{{ old('joined_on', $file?->joined_on?->toDateString()) }}" data-fill-target="#emp-prob" data-fill-months="6" data-fill-note="Filled in as six months after joining; change it if the contract says otherwise."></div>
                        <div class="field"><label for="emp-prob">Probation ends on</label><input id="emp-prob" name="probation_ends_on" type="date" value="{{ old('probation_ends_on', $file?->probation_ends_on?->toDateString()) }}"></div>
                        <div class="field">
                            <label for="emp-out">Probation outcome</label>
                            <select id="emp-out" name="probation_outcome">
                                <option value="">Not decided</option>
                                @foreach (EmployeeProfile::PROBATION_OUTCOMES as $value => $label)
                                    <option value="{{ $value }}" @selected(old('probation_outcome', $file?->probation_outcome) === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field"><label for="emp-al">Annual leave days (blank = company default)</label><input id="emp-al" name="annual_leave_days" type="number" min="0" max="99" step="0.5" inputmode="decimal" value="{{ old('annual_leave_days', $file?->annual_leave_days) }}"></div>
                        <div class="field">
                            @include('hr.partials.person-picker', ['name' => 'buddy_id', 'id' => 'emp-buddy', 'label' => 'Onboarding buddy', 'value' => $file?->buddy_id, 'valueName' => $buddyName ?? '', 'scope' => 'all', 'exclude' => $person->id, 'placeholder' => 'No buddy: type a name'])
                        </div>
                    </div>
                    <button type="submit" class="primary">Save employment details</button>
                    <span class="meta">Leaving is recorded under HR requests, Resignation &amp; exit.</span>
                </form>
            </details>
        @endif
    </div>

    @if ($manages)
        @php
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
        <div class="card" id="documents">
            <h2>Documents ({{ $documents->count() }})</h2>
            @if ($documents->isEmpty())
                <p class="muted">No passport, visa or ID is on file yet.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Kind</th><th>Number</th><th>Expires</th><th>Scan</th>@if ($keeps)<th></th>@endif</tr></thead>
                        <tbody>
                            @foreach ($documents as $document)
                                <tr>
                                    <td>{{ $document->kind->label() }}</td>
                                    <td>{{ $shown($document->number) }}</td>
                                    <td><span class="pill {{ $stagePill($document->stage($today)) }}">{{ $expiry($document) }}</span></td>
                                    <td>@if ($document->document_id)<a href="{{ route('documents.view', $document->document_id) }}" target="_blank" rel="noopener">Open scan</a>@else<span class="meta">No scan</span>@endif</td>
                                    @if ($keeps)
                                        <td>
                                            <form method="POST" action="{{ route('hr.documents.destroy', $document) }}" data-confirm="Remove {{ $person->name }}'s {{ lcfirst($document->kind->label()) }}?">
                                                @csrf @method('DELETE')
                                                <input type="hidden" name="back" value="file">
                                                <button type="submit">Remove</button>
                                            </form>
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            @if ($keeps)
                <details class="hr-action" @if ($documents->isEmpty()) open @endif>
                    <summary>Add or renew a document</summary>
                    <form method="POST" action="{{ route('hr.documents.store', $person) }}" enctype="multipart/form-data">
                        @csrf
                        <input type="hidden" name="back" value="file">
                        <div class="fields">
                            <div class="field">
                                <label for="doc-kind">Kind</label>
                                <select id="doc-kind" name="kind" required>
                                    @foreach (\App\Hr\DocumentKind::cases() as $kind)
                                        <option value="{{ $kind->value }}">{{ $kind->label() }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="field"><label for="doc-no">Number</label><input id="doc-no" name="number" maxlength="60" autocomplete="off" spellcheck="false"></div>
                            <div class="field"><label for="doc-exp">Expires on</label><input id="doc-exp" name="expires_on" type="date"></div>
                            <div class="field"><label for="doc-scan">Scan (PDF, JPG or PNG)</label><input id="doc-scan" name="scan" type="file" accept=".pdf,.jpg,.jpeg,.png"></div>
                        </div>
                        <button type="submit" class="primary">Save document</button>
                        <span class="meta">Saving a passport, visa or ID again replaces the old one. The person and HR are warned 60, 30 and 7 days before it expires.</span>
                    </form>
                </details>
            @endif
        </div>
    @endif

    @if ($seesAll || $manages)
        <div class="card" id="personal">
            <h2>Personal</h2>
            <div class="scroll">
                <table>
                    <tbody>
                        <tr><th scope="row">Title</th><td>{{ $shown($file?->title) }}</td></tr>
                        <tr><th scope="row">Full name</th><td>{{ $person->name }}</td></tr>
                        <tr><th scope="row">Gender</th><td>{{ EmployeeProfile::GENDERS[$file?->gender] ?? '—' }}</td></tr>
                        <tr><th scope="row">Marital status</th><td>{{ EmployeeProfile::MARITAL_STATUSES[$file?->marital_status] ?? '—' }}</td></tr>
                        <tr><th scope="row">Date of birth</th><td>{{ $file?->date_of_birth?->format('j M Y') ?? '—' }}</td></tr>
                        <tr><th scope="row">Nationality</th><td>{{ $shown($file?->nationality) }}</td></tr>
                        <tr><th scope="row">Work email</th><td>{{ $shown($file?->work_email ?? $person->email) }}</td></tr>
                        <tr><th scope="row">Joined on</th><td>{{ $file?->joined_on?->format('j M Y') ?? '—' }}</td></tr>
                        <tr><th scope="row">Earlier employee no.</th><td>{{ $shown($file?->previous_employee_no) }}</td></tr>
                        <tr><th scope="row">Personal phone</th><td>{{ $shown($file?->personal_phone) }}</td></tr>
                        <tr><th scope="row">Emergency contact</th><td>{{ $shown($file?->emergency_contact) }}</td></tr>
                    </tbody>
                </table>
            </div>
            @if ($keeps)
                <details class="hr-action">
                    <summary>Change personal details</summary>
                    <form method="POST" action="{{ route('hr.people.file.personal', $person) }}">
                        @csrf @method('PUT')
                        <div class="fields">
                            <div class="field">
                                <label for="per-title">Title</label>
                                <select id="per-title" name="title">
                                    <option value="">None</option>
                                    @foreach (EmployeeProfile::TITLES as $value => $label)
                                        <option value="{{ $value }}" @selected(old('title', $file?->title) === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="field"><label for="per-name">Full name</label><input id="per-name" name="name" required maxlength="100" autocomplete="off" value="{{ old('name', $person->name) }}"></div>
                            <div class="field">
                                <label for="per-gender">Gender</label>
                                <select id="per-gender" name="gender">
                                    <option value="">Not recorded</option>
                                    @foreach (EmployeeProfile::GENDERS as $value => $label)
                                        <option value="{{ $value }}" @selected($file?->gender === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="field">
                                <label for="per-marital">Marital status</label>
                                <select id="per-marital" name="marital_status">
                                    <option value="">Not recorded</option>
                                    @foreach (EmployeeProfile::MARITAL_STATUSES as $value => $label)
                                        <option value="{{ $value }}" @selected($file?->marital_status === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="field"><label for="per-dob">Date of birth</label><input id="per-dob" name="date_of_birth" type="date" value="{{ $file?->date_of_birth?->toDateString() }}"></div>
                            <div class="field"><label for="per-nat">Nationality</label>@include('hr.partials.nationality', ['id' => 'per-nat', 'current' => $file?->nationality])</div>
                            <div class="field"><label for="per-email">Work email (blank = sign-in email)</label><input id="per-email" name="work_email" type="email" maxlength="160" value="{{ $file?->work_email }}"></div>
                            <div class="field"><label for="per-prev">Earlier employee no.</label><input id="per-prev" name="previous_employee_no" maxlength="30" value="{{ $file?->previous_employee_no }}"></div>
                            <div class="field"><label for="per-phone">Personal phone</label><input id="per-phone" name="personal_phone" type="tel" inputmode="tel" maxlength="40" autocomplete="off" placeholder="+971 50 123 4567" value="{{ old('personal_phone', $file?->personal_phone) }}"></div>
                            <div class="field"><label for="per-emergency">Emergency contact</label><input id="per-emergency" name="emergency_contact" maxlength="160" autocomplete="off" placeholder="Name, relation and phone" value="{{ old('emergency_contact', $file?->emergency_contact) }}"></div>
                        </div>
                        <button type="submit" class="primary">Save personal details</button>
                    </form>
                </details>
            @endif
        </div>
    @endif

    @if ($seesAll)
        <div class="card" id="bank">
            <h2>Bank</h2>
            <p class="meta">Where pay is sent. {{ $own ? 'Only you and HR see this.' : 'Only HR and '.$person->name.' see this, and each time you open this page is recorded.' }}</p>
            <div class="scroll">
                <table>
                    <tbody>
                        <tr><th scope="row">Bank</th><td>{{ $shown($file?->bank_name) }}</td></tr>
                        <tr><th scope="row">IBAN or account number</th><td>{{ $shown($file?->bank_account) }}</td></tr>
                        <tr><th scope="row">IBAN for salary files</th><td>{{ $shown($file?->iban) }}</td></tr>
                        <tr><th scope="row">Bank routing code</th><td>{{ $shown($file?->bank_routing_code) }}</td></tr>
                        <tr><th scope="row">Labour card or person id</th><td>{{ $shown($file?->labour_card_no) }}</td></tr>
                    </tbody>
                </table>
            </div>
            @if ($keeps)
                <details class="hr-action">
                    <summary>Change bank details</summary>
                    <form method="POST" action="{{ route('hr.people.file.bank', $person) }}">
                        @csrf @method('PUT')
                        <div class="fields">
                            <div class="field"><label for="bank-name">Bank</label><input id="bank-name" name="bank_name" maxlength="120" autocomplete="off" value="{{ $file?->bank_name }}"></div>
                            <div class="field"><label for="bank-account">IBAN or account number</label><input id="bank-account" name="bank_account" maxlength="60" autocomplete="off" value="{{ $file?->bank_account }}"></div>
                            <div class="field"><label for="bank-iban">IBAN for salary files</label><input id="bank-iban" name="iban" maxlength="42" autocomplete="off" value="{{ $file?->iban }}"></div>
                            <div class="field"><label for="bank-routing">Bank routing code (9 digits)</label><input id="bank-routing" name="bank_routing_code" maxlength="9" inputmode="numeric" autocomplete="off" value="{{ $file?->bank_routing_code }}"></div>
                            <div class="field"><label for="bank-labour-card">Labour card or person id (14 digits)</label><input id="bank-labour-card" name="labour_card_no" maxlength="14" inputmode="numeric" autocomplete="off" value="{{ $file?->labour_card_no }}"></div>
                        </div>
                        <p class="meta">The routing code and labour card or person id are needed for the UAE Wage Protection System file.</p>
                        <button type="submit" class="primary">Save bank details</button>
                    </form>
                </details>
            @endif
        </div>

        <div class="card" id="pay">
            <h2>Pay</h2>
            @if ($employmentType === 'consultant')
                <p class="meta">For a consultant this is the monthly fee. Gratuity does not apply.</p>
            @endif
            @if ($currentPay)
                <p>
                    <strong>{{ $money($currentPay->gross(), $currentPay->currency) }}</strong> a month since {{ $currentPay->effective_on->format('j M Y') }}:
                    @foreach (EmployeePay::PARTS as $part => $label)
                        {{ lcfirst($label) }} {{ $money($currentPay->amount($part), $currentPay->currency) }}@if (! $loop->last), @endif
                    @endforeach
                </p>
            @else
                <p class="muted">No pay is recorded{{ $manages ? ' yet' : '. Ask HR if this is wrong' }}.</p>
            @endif

            @if ($manages)
                @if ($payHistory->isNotEmpty())
                    <h3>Pay history</h3>
                    <div class="scroll">
                        <table>
                            <thead><tr><th>From</th><th>Currency</th><th>Basic</th><th>Housing</th><th>Transport</th><th>Other</th><th>Total a month</th><th>What for</th><th>Recorded by</th></tr></thead>
                            <tbody>
                                @foreach ($payHistory as $row)
                                    <tr>
                                        <td>{{ $row->effective_on->format('j M Y') }}@if ($row->effective_on->greaterThan($today)) <span class="pill pill-blue">Not yet in force</span>@elseif ($currentPay && $row->id === $currentPay->id) <span class="pill pill-green">Current</span>@endif</td>
                                        <td>{{ $row->currency }}</td>
                                        @foreach (EmployeePay::PARTS as $part => $label)
                                            <td>{{ number_format($row->amount($part), 2) }}</td>
                                        @endforeach
                                        <td>{{ number_format($row->gross(), 2) }}</td>
                                        <td>{{ $row->reason ?? '—' }}</td>
                                        <td>{{ $row->creator?->name ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                @if (! $keeps)
                    <p class="meta"><a href="#change-requests">Ask for a change to your pay</a>. Your manager approves it.</p>
                @else
                    <details class="hr-action" @if ($payHistory->isEmpty()) open @endif>
                        <summary>Record a pay change</summary>
                        <form method="POST" action="{{ route('hr.people.pay.store', $person) }}" data-confirm="Record this pay for {{ $person->name }}? Pay that is recorded stays in the history.">
                            @csrf
                            <div class="fields">
                                <div class="field"><label for="pay-from">From</label><input id="pay-from" name="effective_on" type="date" value="{{ old('effective_on', $today->toDateString()) }}" required></div>
                                <div class="field"><label for="pay-currency">Currency, three-letter code</label><input id="pay-currency" name="currency" minlength="3" maxlength="3" value="{{ old('currency', $payCurrency) }}" required></div>
                                @foreach (EmployeePay::PARTS as $part => $label)
                                    <div class="field"><label for="pay-{{ $part }}">{{ $label }}, a month</label><x-hr.money-input id="pay-{{ $part }}" name="{{ $part }}" :value="old($part, $currentPay?->{$part})" :currency="null" currency-from="#pay-currency" :required="$part === 'basic'" /></div>
                                @endforeach
                                <div class="field"><label for="pay-reason">What for</label><input id="pay-reason" name="reason" maxlength="200" placeholder="Joining, yearly review, promotion…" value="{{ old('reason') }}" required></div>
                            </div>
                            <button type="submit" class="primary">Record pay</button>
                        </form>
                    </details>
                @endif
            @endif
        </div>

        <div class="card" id="dependants">
            <h2>Dependants and nominees ({{ $dependants->count() }})</h2>
            <p class="meta">Family who depend on {{ $own ? 'you' : $person->name }}. A nominee is the person named to receive what the company owes {{ $own ? 'you' : 'them' }}.</p>
            @forelse ($dependants as $dependant)
                <details>
                    <summary>
                        {{ $dependant->name }} · {{ EmployeeDependant::RELATIONS[$dependant->relation] ?? $dependant->relation }}@if ($dependant->date_of_birth) · born {{ $dependant->date_of_birth->format('j M Y') }}@endif
                        @if ($dependant->is_nominee) <span class="pill pill-blue">Nominee</span>@endif
                    </summary>
                    @if ($keepsDependants)
                        <form method="POST" action="{{ route('hr.dependants.update', $dependant) }}">
                            @csrf @method('PUT')
                            @include('hr.organisation.partials.dependant-fields', ['dependant' => $dependant, 'key' => $dependant->id])
                            <button type="submit" class="primary">Save</button>
                        </form>
                        <form method="POST" action="{{ route('hr.dependants.destroy', $dependant) }}" data-confirm="Remove {{ $dependant->name }} from the file?">
                            @csrf @method('DELETE')
                            <button type="submit">Remove {{ $dependant->name }}</button>
                        </form>
                    @endif
                </details>
            @empty
                <p class="muted">Nobody is recorded.</p>
            @endforelse
            @if ($keepsDependants)
                <details class="hr-action" @if ($dependants->isEmpty()) open @endif>
                    <summary>Add a dependant</summary>
                    <form method="POST" action="{{ route('hr.people.dependants.store', $person) }}">
                        @csrf
                        @include('hr.organisation.partials.dependant-fields', ['dependant' => null, 'key' => 'new'])
                        <button type="submit" class="primary">Add dependant</button>
                    </form>
                </details>
            @endif
        </div>
    @endif

    @include('hr.organisation.partials.position-file')
    @include('hr.assets.partials.file')
    @include('hr.movements.partials.probation-file')
    @include('hr.movements.partials.file-cards')
    @include('hr.rewards.partials.file')
    @include('hr.payroll.partials.file')
    @include('hr.attendance.partials.file')
</x-layouts.app>
