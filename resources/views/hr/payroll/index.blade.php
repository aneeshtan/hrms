@php
    use App\Models\HrPayrollRun;
@endphp
<x-layouts.app title="Payroll">
    @include('hr.payroll.partials.top', ['heading' => 'Payroll', 'intro' => 'Each month HR gathers every person\'s pay inputs. A company paid by an outside provider sends them to the provider; a company whose payroll is worked out here is taken from gross to net, with payslips, bank files and loans. HR also keeps provisions for gratuity and leave and hands staff cost to Finance. Only HR whose access includes pay sees this page, and only for the companies it covers.'])

    <div class="card">
        <p class="meta">
            Choose how each company is paid under <a href="{{ route('hr.payroll.components') }}">Pay components</a>. Worked out here, net pay comes from the company's components, each person's pay structure, unpaid leave, overtime, expenses, loans and one-off lines; employer and employee percentages cover a simple pension or social insurance. Statutory tables and tax (GPSSA, GOSI, PASI, income tax) are not built in: enter a simple rate as a component, or leave the company with its provider. Country payroll calculators (India, Türkiye, Brazil and China) are not part of {{ app(\App\Branding\Branding::class)->productName() }}.
            @unless ($hasAttendance) Attendance is not available yet, so overtime and absences are not shown; unpaid days come from approved unpaid leave. @endunless
            @unless ($hasExpenses) Expense claims are not available yet, so expenses are left empty. @endunless
        </p>
    </div>

    <div class="card" id="runs">
        <h2>Monthly inputs and runs</h2>
        <p class="meta">Open a month for a company to gather each person's pay at month end, days to pay for joiners and leavers, unpaid leave, overtime, expenses, an approved bonus paid that month, finalised final settlements and one-off lines. Someone other than the preparer, with no line in the run, checks it; then HR sends the file to the provider, marks it sent and locks it.</p>
        @if ($runs->isEmpty())
            <p class="muted">No month is open yet.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Company</th><th>Month</th><th>People</th><th>Status</th><th>Prepared by</th><th>Checked by</th></tr></thead>
                    <tbody>
                        @foreach ($runs as $run)
                            <tr>
                                <td><a href="{{ route('hr.payroll.runs.show', $run) }}">{{ $run->company?->name }}</a>@if ($run->include_branches) <span class="meta">with branches</span>@endif</td>
                                <td>{{ $run->period() }}@if ($run->isOffCycle()) <span class="pill pill-blue">Off-cycle</span>@endif</td>
                                <td>{{ $run->lines_count }}</td>
                                <td><span class="pill {{ HrPayrollRun::PILLS[$run->status] ?? 'pill-gray' }}">{{ HrPayrollRun::STATUSES[$run->status] ?? $run->status }}</span></td>
                                <td>{{ $run->preparer?->name ?? '—' }}</td>
                                <td>{{ $run->checker?->name ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <details class="hr-action" @if ($runs->isEmpty()) open @endif>
            <summary>Open a month</summary>
            @if ($companies->isEmpty())
                <p class="muted">Add a company on the Organisation page first.</p>
            @else
                <form method="POST" action="{{ route('hr.payroll.runs.store') }}">
                    @csrf
                    <div class="fields">
                        <div class="field">
                            <label for="run-company">Company</label>
                            <select id="run-company" name="company_id" required>
                                @foreach ($companies as $company)
                                    <option value="{{ $company->id }}" @selected((int) old('company_id') === $company->id)>{{ $company->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field"><label for="run-month">Month</label><input id="run-month" name="month" type="month" value="{{ old('month', $defaultMonth) }}" required></div>
                    </div>
                    <p><label><input type="checkbox" name="include_branches" value="1" @checked(old('include_branches'))> Take in the people of its branches too</label></p>
                    <p class="meta">Use this when a branch has no payroll of its own. Someone already in another run of the month is left out, so nobody is paid twice.</p>
                    <button type="submit" class="primary">Gather the inputs</button>
                </form>
            @endif
        </details>
    </div>

    @if ($engineCompanies->isNotEmpty())
        <div class="card" id="off-cycle">
            <h2>Off-cycle run</h2>
            <p class="meta">A one-off run beside the month's own run, for chosen people: a bonus, arrears or a correction. Only one-off lines are paid; monthly pay, leave, overtime and loans stay in the month's run. It is checked by a second person and paid like any run.</p>
            <details class="hr-action">
                <summary>Open an off-cycle run</summary>
                <form method="POST" action="{{ route('hr.payroll.off-cycle.store') }}">
                    @csrf
                    <div class="fields">
                        <div class="field">
                            <label for="off-company">Company</label>
                            <select id="off-company" name="company_id" required>
                                @foreach ($engineCompanies as $company)
                                    <option value="{{ $company->id }}" @selected((int) old('company_id') === $company->id)>{{ $company->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field"><label for="off-month">Month</label><input id="off-month" name="month" type="month" value="{{ old('month', $defaultMonth) }}" required></div>
                        <div class="field"><label for="off-title">What it is for</label><input id="off-title" name="title" maxlength="120" placeholder="Year-end bonus" value="{{ old('title') }}" required></div>
                        <div class="field"><label for="off-component">Pay each person, optional</label>
                            <select id="off-component" name="component">
                                <option value="">Nothing yet: I add lines on the run</option>
                                <option value="BONUS" @selected(old('component') === 'BONUS')>Bonus</option>
                                <option value="ARREARS" @selected(old('component') === 'ARREARS')>Arrears</option>
                                <option value="CORRECTION" @selected(old('component') === 'CORRECTION')>Correction</option>
                            </select>
                        </div>
                        <div class="field"><label for="off-amount">Amount each</label><input id="off-amount" name="amount" type="number" step="0.01" min="0" value="{{ old('amount') }}"></div>
                    </div>
                    <div class="field"><label for="off-people">Employee numbers, one per line or separated by commas</label><textarea id="off-people" name="employee_nos" rows="4" required>{{ old('employee_nos') }}</textarea></div>
                    <p><label><input type="checkbox" name="include_branches" value="1" @checked(old('include_branches'))> People of its branches may be included</label></p>
                    <button type="submit" class="primary">Open the off-cycle run</button>
                </form>
            </details>
        </div>
    @endif

    <div class="card" id="budgets">
        <h2>Headcount and cost budgets {{ $year }}</h2>
        <p class="meta">A budget for a company, or one of its cost centres, for the year. The budget to date is the annual cost over the months up to the latest payroll run; the actual cost is gross pay, bonus and one-off lines of the year's runs in the budget's currency.</p>
        <form method="GET" action="{{ route('hr.payroll.index') }}" class="row" style="gap:6px;align-items:end">
            <div class="field"><label for="budget-year-view">Year</label><input id="budget-year-view" name="year" type="number" min="2000" max="2100" value="{{ $year }}"></div>
            <button type="submit">Show</button>
        </form>
        @if ($budgets === [])
            <p class="muted">No budget is set for {{ $year }}.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Company</th><th>Cost centre</th><th>Currency</th><th>Headcount budget</th><th>Headcount now</th><th>Annual budget</th><th>Months run</th><th>Budget to date</th><th>Actual to date</th><th>Left to date</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($budgets as $row)
                            <tr>
                                <td>{{ $row['budget']->company?->name }}</td>
                                <td>{{ $row['budget']->costCentre ? $row['budget']->costCentre->code.' '.$row['budget']->costCentre->name : 'Whole company' }}</td>
                                <td>{{ $row['budget']->currency }}</td>
                                <td>{{ $row['budget']->headcount }}</td>
                                <td>{{ $row['actual_headcount'] }}</td>
                                <td>{{ number_format((float) $row['budget']->annual_cost, 2) }}</td>
                                <td>{{ $row['months'] }}</td>
                                <td>{{ number_format($row['budget_to_date'], 2) }}</td>
                                <td>{{ number_format($row['actual_cost'], 2) }}</td>
                                <td><span class="pill {{ $row['difference'] < 0 ? 'pill-red' : 'pill-green' }}">{{ number_format($row['difference'], 2) }}</span></td>
                                <td>
                                    <form method="POST" action="{{ route('hr.payroll.budgets.destroy', $row['budget']) }}" data-confirm="Remove this budget?">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit">Remove</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <details class="hr-action">
            <summary>Set a budget</summary>
            @if ($companies->isEmpty())
                <p class="muted">Add a company on the Organisation page first.</p>
            @else
                <form method="POST" action="{{ route('hr.payroll.budgets.store') }}">
                    @csrf
                    <div class="fields">
                        <div class="field"><label for="budget-year">Year</label><input id="budget-year" name="year" type="number" min="2000" max="2100" value="{{ old('year', $year) }}" required></div>
                        <div class="field">
                            <label for="budget-company">Company</label>
                            <select id="budget-company" name="company_id" required>
                                @foreach ($companies as $company)
                                    <option value="{{ $company->id }}">{{ $company->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="budget-centre">Cost centre</label>
                            <select id="budget-centre" name="cost_centre_id">
                                <option value="">Whole company</option>
                                @foreach ($costCentres as $centre)
                                    <option value="{{ $centre->id }}">{{ $centre->code }} {{ $centre->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field"><label for="budget-headcount">Headcount</label><input id="budget-headcount" name="headcount" type="number" min="0" step="1" required></div>
                        <div class="field"><label for="budget-cost">Annual cost</label><x-hr.money-input id="budget-cost" name="annual_cost" currency="USD" currency-from="#budget-currency" required /></div>
                        <div class="field"><label for="budget-currency">Currency, three-letter code</label><input id="budget-currency" name="currency" minlength="3" maxlength="3" value="USD"></div>
                    </div>
                    <button type="submit" class="primary">Save the budget</button>
                </form>
            @endif
        </details>
    </div>
</x-layouts.app>
