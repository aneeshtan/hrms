{{-- Added to the staff file page: the person's payslips and loans, to the person and to HR who sees their pay; and their
     pay structure, to HR who sees their pay, when their company's payroll is worked out here. Expects $person, $own,
     $manages, $seesAll, $keeps and $today. --}}
@php
    $payrollHr = $manages && $seesAll && app(\App\Hr\Payroll\PayAccess::class)->coversPerson(auth()->user(), $person);
    $payrollCompany = $person->employeeProfile?->company;
@endphp
@if ($own || $payrollHr)
    @php
        $payslipLines = app(\App\Hr\Payroll\Payslips::class)->of($person);
        $loanService = app(\App\Hr\Payroll\Loans::class);
        $personLoans = $loanService->of($person)->reject(fn ($loan): bool => $loan->status === \App\Models\HrLoan::DECLINED);
    @endphp
    @if ($payslipLines->isNotEmpty() || $payrollCompany?->payroll_engine)
        <div class="card" id="payslips">
            <h2>Payslips</h2>
            <p class="meta">{{ $own ? 'Only you and HR who works with pay see these.' : 'Only HR who works with pay and '.$person->name.' see these.' }} A payslip appears once its month's pay is paid.</p>
            @include('hr.payroll.partials.payslips', ['payslipLines' => $payslipLines])
        </div>
    @endif

    @if ($personLoans->isNotEmpty())
        <div class="card" id="loans">
            <h2>Loans and salary advances</h2>
            <div class="scroll">
                <table>
                    <thead><tr><th>Kind</th><th>Lent</th><th>Instalments paid</th><th>From</th><th>Balance</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($personLoans as $loan)
                            @php $loanBalance = $loanService->balance($loan); @endphp
                            <tr>
                                <td>{{ $loan->kindLabel() }}</td>
                                <td>{{ $loan->currency }} {{ number_format((float) $loan->amount, 2) }}</td>
                                <td>{{ $loanBalance['instalments_taken'] }} of {{ $loan->instalments }}</td>
                                <td>{{ $loan->starts_on->format('M Y') }}</td>
                                <td><strong>{{ $loan->currency }} {{ \App\Hr\Payroll\GrossToNet::money($loanBalance['balance']) }}</strong></td>
                                <td><span class="pill {{ \App\Models\HrLoan::PILLS[$loan->status] ?? 'pill-gray' }}">{{ \App\Models\HrLoan::STATUSES[$loan->status] ?? $loan->status }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($payrollHr)
                <p class="meta">Kept on <a href="{{ route('hr.payroll.loans') }}">Loans and advances</a>.</p>
            @endif
        </div>
    @endif
@endif

@if ($payrollHr && $payrollCompany?->payroll_engine)
    @php
        $structureService = app(\App\Hr\Payroll\PayStructures::class);
        $structureComponents = $structureService->componentsFor($person);
        $structureHistory = $structureService->history($person);
        $structureNow = $structureService->at($person, $today);
        $structurePay = app(\App\Hr\Org\Pay::class)->current($person);
    @endphp
    <div class="card" id="pay-structure">
        <h2>Pay structure</h2>
        <p class="meta">Basic, housing, transport and other allowance are the pay above. Here are {{ $payrollCompany->name }}'s other monthly components for {{ $person->name }}, and the percentage components that do not apply to them. A change is kept from its date; the earlier rows stay as the history.</p>
        @if ($structureHistory->isEmpty())
            <p class="muted">Only the pay above: no other components.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>From</th><th>Currency</th><th>Components</th><th>Not applied</th><th>What for</th><th>Recorded by</th></tr></thead>
                    <tbody>
                        @foreach ($structureHistory as $row)
                            <tr>
                                <td>{{ $row->effective_on->format('j M Y') }}@if ($structureNow && $row->id === $structureNow->id) <span class="pill pill-green">Current</span>@elseif ($row->effective_on->greaterThan($today)) <span class="pill pill-blue">Not yet in force</span>@endif</td>
                                <td>{{ $row->currency }}</td>
                                <td>
                                    @forelse ($row->amounts() as $code => $amount)
                                        {{ $structureComponents->firstWhere('code', $code)?->name ?? $code }} {{ number_format($amount, 2) }}@if (! $loop->last), @endif
                                    @empty
                                        —
                                    @endforelse
                                </td>
                                <td>{{ $row->off() === [] ? '—' : implode(', ', array_map(fn ($code) => $structureComponents->firstWhere('code', $code)?->name ?? $code, $row->off())) }}</td>
                                <td>{{ $row->reason ?? '—' }}</td>
                                <td>{{ $row->creator?->name ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($keeps && $structureComponents->isNotEmpty())
            <details class="hr-action">
                <summary>Record a pay structure</summary>
                <form method="POST" action="{{ route('hr.payroll.structures.store', $person) }}">
                    @csrf
                    <div class="fields">
                        <div class="field"><label for="structure-from">From</label><input id="structure-from" name="effective_on" type="date" value="{{ old('effective_on', $today->toDateString()) }}" required></div>
                        <div class="field"><label for="structure-currency">Currency, three-letter code</label><input id="structure-currency" name="currency" minlength="3" maxlength="3" value="{{ old('currency', $structureNow?->currency ?? $structurePay?->currency ?? $payrollCompany->currency ?? 'USD') }}" required></div>
                        @foreach ($structureComponents->filter(fn ($component) => $component->isPersonal()) as $component)
                            <div class="field"><label for="structure-{{ $component->code }}">{{ $component->name }} ({{ strtolower(\App\Models\HrPayComponent::KINDS[$component->kind] ?? $component->kind) }}), a month</label><input id="structure-{{ $component->code }}" name="amounts[{{ $component->code }}]" type="number" step="0.01" min="0" value="{{ old('amounts.'.$component->code, $structureNow?->amounts()[$component->code] ?? '') }}"></div>
                        @endforeach
                        <div class="field"><label for="structure-reason">What for</label><input id="structure-reason" name="reason" maxlength="200" value="{{ old('reason') }}" required></div>
                    </div>
                    @foreach ($structureComponents->reject(fn ($component) => $component->isPersonal()) as $component)
                        <p><label><input type="checkbox" name="off[]" value="{{ $component->code }}" @checked(in_array($component->code, old('off', $structureNow?->off() ?? []), true))> {{ $component->name }} ({{ $component->describe() }}) does not apply</label></p>
                    @endforeach
                    <button type="submit" class="primary">Record the structure</button>
                </form>
            </details>
        @endif
    </div>
@endif
