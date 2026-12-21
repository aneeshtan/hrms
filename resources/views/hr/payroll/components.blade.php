@php
    use App\Models\HrPayComponent;
@endphp
<x-layouts.app title="Pay components">
    @include('hr.payroll.partials.top', ['heading' => 'Pay components', 'intro' => 'The earnings, deductions and employer costs of each company, and whether its payroll is worked out here. Only HR whose access includes pay sees this page, and only for the companies it covers.'])

    @if ($companies->isEmpty() || $company === null)
        <div class="card"><p class="muted">Add a company on the Organisation page first.</p></div>
    @else
        <div class="card">
            <form method="GET" action="{{ route('hr.payroll.components') }}" class="row">
                <div class="field">
                    <label for="pick-company">Company</label>
                    <select id="pick-company" name="company">
                        @foreach ($companies as $choice)
                            <option value="{{ $choice->id }}" @selected($company->id === $choice->id)>{{ $choice->name }}</option>
                        @endforeach
                    </select>
                </div>
                <button type="submit">Show</button>
            </form>
        </div>

        <div class="card" id="settings">
            <h2>Payroll of {{ $company->name }}</h2>
            <p>
                @if ($company->payroll_engine)
                    <span class="pill pill-green">Worked out here</span> Each run takes every person from gross to net, gives bank files once a second person checks it, and releases payslips when it is marked paid.
                @else
                    <span class="pill pill-gray">Outside provider</span> Runs gather the inputs for the payroll provider, who works out net pay. Turn on working it out here to get net pay, payslips, bank files, loans and off-cycle runs.
                @endif
            </p>
            <form method="POST" action="{{ route('hr.payroll.settings.update', $company) }}">
                @csrf @method('PUT')
                <p><label><input type="checkbox" name="payroll_engine" value="1" @checked(old('payroll_engine', $company->payroll_engine))> Work out this company's payroll here</label></p>
                <div class="fields">
                    <div class="field"><label for="wps-employer">Employer id of the Ministry of Human Resources (13 digits, for WPS)</label><input id="wps-employer" name="wps_employer_id" maxlength="20" inputmode="numeric" autocomplete="off" value="{{ old('wps_employer_id', $company->wps_employer_id) }}"></div>
                    <div class="field"><label for="wps-bank">Routing code of the company's bank (9 digits)</label><input id="wps-bank" name="wps_bank_code" maxlength="12" inputmode="numeric" autocomplete="off" value="{{ old('wps_bank_code', $company->wps_bank_code) }}"></div>
                </div>
                <p class="meta">The Wage Protection System ids are needed only for the UAE salary information file. Each person's labour card number, IBAN and bank routing code are kept on their staff file, under Bank.</p>
                <button type="submit" class="primary">Save the settings</button>
            </form>
        </div>

        <div class="card" id="components">
            <h2>Components ({{ $components->count() }})</h2>
            <p class="meta">
                Basic, housing, transport and other allowance come from each person's pay on the staff file. Other fixed monthly components are set on each person's pay structure, on their staff file. Percentage components apply to everyone in the company unless switched off on their pay structure. One-off components are added to a person's line in a run.
                Monthly amounts are paid for the calendar days employed in the month. Overtime is hours × monthly basic ÷ 240 × the rate.
            </p>
            <div class="scroll">
                <table>
                    <thead><tr><th>Code</th><th>Name</th><th>Kind</th><th>Amount</th><th>How often</th><th>WPS</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($components as $component)
                            <tr id="component-{{ $component->id }}">
                                <td>{{ $component->code }}</td>
                                <td>{{ $component->name }}</td>
                                <td>{{ HrPayComponent::KINDS[$component->kind] ?? $component->kind }}</td>
                                <td>{{ $component->describe() }}</td>
                                <td>{{ HrPayComponent::RECURRENCES[$component->recurrence] ?? $component->recurrence }}</td>
                                <td>{{ HrPayComponent::WPS_PARTS[$component->wps_part] ?? $component->wps_part }}</td>
                                <td><span class="pill {{ $component->is_active ? 'pill-green' : 'pill-gray' }}">{{ $component->is_active ? 'In use' : 'Off' }}</span></td>
                                <td>
                                    <details>
                                        <summary>Change</summary>
                                        <form method="POST" action="{{ route('hr.payroll.components.update', $component) }}">
                                            @csrf @method('PUT')
                                            <div class="fields">
                                                <div class="field"><label for="c-name-{{ $component->id }}">Name</label><input id="c-name-{{ $component->id }}" name="name" maxlength="80" value="{{ $component->name }}" required></div>
                                                @if ($component->system_key === null)
                                                    @include('hr.payroll.partials.component-kind', ['component' => $component, 'key' => $component->id])
                                                @elseif ($component->method === HrPayComponent::HOURLY)
                                                    <div class="field"><label for="c-rate-{{ $component->id }}">Rate (times the hourly basic)</label><input id="c-rate-{{ $component->id }}" name="rate" type="number" step="0.01" min="0" max="5" value="{{ (float) $component->rate }}"></div>
                                                @endif
                                                <div class="field">
                                                    <label for="c-wps-{{ $component->id }}">Counts for WPS as</label>
                                                    <select id="c-wps-{{ $component->id }}" name="wps_part">
                                                        @foreach (HrPayComponent::WPS_PARTS as $value => $label)
                                                            <option value="{{ $value }}" @selected($component->wps_part === $value)>{{ $label }}</option>
                                                        @endforeach
                                                    </select>
                                                </div>
                                                <div class="field"><label for="c-order-{{ $component->id }}">Order</label><input id="c-order-{{ $component->id }}" name="sort_order" type="number" min="0" max="999" value="{{ $component->sort_order }}"></div>
                                            </div>
                                            @if ($component->system_key === null || $component->system_key === HrPayComponent::SYSTEM_OVERTIME)
                                                <p><label><input type="checkbox" name="is_active" value="1" @checked($component->is_active)> In use</label></p>
                                            @else
                                                <input type="hidden" name="is_active" value="1">
                                                <p class="meta">The engine fills this in, so it stays in use.</p>
                                            @endif
                                            <button type="submit">Save</button>
                                        </form>
                                    </details>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <details class="hr-action">
                <summary>Add a component</summary>
                <form method="POST" action="{{ route('hr.payroll.components.store') }}">
                    @csrf
                    <input type="hidden" name="company_id" value="{{ $company->id }}">
                    <div class="fields">
                        <div class="field"><label for="c-code-new">Code</label><input id="c-code-new" name="code" maxlength="20" placeholder="PHONE" value="{{ old('code') }}" required></div>
                        <div class="field"><label for="c-name-new">Name</label><input id="c-name-new" name="name" maxlength="80" placeholder="Phone allowance" value="{{ old('name') }}" required></div>
                        @include('hr.payroll.partials.component-kind', ['component' => null, 'key' => 'new'])
                        <div class="field">
                            <label for="c-wps-new">Counts for WPS as</label>
                            <select id="c-wps-new" name="wps_part">
                                @foreach (HrPayComponent::WPS_PARTS as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field"><label for="c-order-new">Order</label><input id="c-order-new" name="sort_order" type="number" min="0" max="999" value="90"></div>
                    </div>
                    <p><label><input type="checkbox" name="is_active" value="1" checked> In use</label></p>
                    <button type="submit" class="primary">Add the component</button>
                </form>
            </details>
        </div>
    @endif
</x-layouts.app>
