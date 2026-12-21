@php
    use App\Models\EmployeeMovement;
    use App\Models\EmployeeProfile;

    $value = fn (string $field) => old($field, $current[$field] ?? null);
@endphp
<x-layouts.app title="Movements">
    @include('hr.partials.nav')
    <h1>Movements</h1>
    @include('hr.movements.partials.tabs')
    <p class="muted">Changes to someone's job: a transfer, promotion, new manager, new pay, rehire or correction. One person in HR prepares the change and someone else in HR, or an administrator, approves it. It reaches the person's file on the date you set.</p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    <div class="card" id="waiting">
        <h2>Waiting for approval ({{ $waiting->total() }})</h2>
        @forelse ($waiting as $row)
            @include('hr.movements.partials.movement', ['row' => $row])
            @if ($row['canApprove'])
                <form method="POST" action="{{ route('hr.movements.decide', $row['movement']) }}" data-confirm="Approve this movement for {{ $row['movement']->user?->name }}? {{ $row['movement']->effective_on->lessThanOrEqualTo($today) ? 'It is applied to their staff file at once.' : 'It reaches their staff file on '.$row['movement']->effective_on->format('j M Y').'.' }}">
                    @csrf @method('PUT')
                    <input type="hidden" name="action" value="approve">
                    <button type="submit" class="primary">Approve</button>
                </form>
                <details class="hr-action">
                    <summary>Decline</summary>
                    <form method="POST" action="{{ route('hr.movements.decide', $row['movement']) }}">
                        @csrf @method('PUT')
                        <input type="hidden" name="action" value="decline">
                        <div class="fields">
                            <div class="field"><label for="decline-{{ $row['movement']->id }}">Why</label><input id="decline-{{ $row['movement']->id }}" name="note" maxlength="300" required></div>
                        </div>
                        <button type="submit">Decline movement</button>
                    </form>
                </details>
            @else
                <p class="meta">{{ $row['movement']->created_by === $viewer->id ? 'You prepared this, so someone else in HR, or an administrator, approves it.' : 'This is about you, so someone else decides it.' }}</p>
                @if ($row['movement']->created_by === $viewer->id)
                    <form method="POST" action="{{ route('hr.movements.decide', $row['movement']) }}" data-confirm="Cancel this movement?">
                        @csrf @method('PUT')
                        <input type="hidden" name="action" value="cancel">
                        <button type="submit">Cancel movement</button>
                    </form>
                @endif
            @endif
            @unless ($loop->last)<hr>@endunless
        @empty
            <p class="muted">Nothing is waiting.</p>
        @endforelse
        @include('hr.rewards.partials.pager', ['rows' => $waiting])
    </div>

    <div class="card" id="scheduled">
        <h2>Approved, not yet in effect ({{ $scheduled->total() }})</h2>
        @forelse ($scheduled as $row)
            @include('hr.movements.partials.movement', ['row' => $row])
            <form method="POST" action="{{ route('hr.movements.decide', $row['movement']) }}" data-confirm="Cancel this approved movement? It will not reach the staff file.">
                @csrf @method('PUT')
                <input type="hidden" name="action" value="cancel">
                <button type="submit">Cancel movement</button>
            </form>
            @unless ($loop->last)<hr>@endunless
        @empty
            <p class="muted">No movement is waiting for its date.</p>
        @endforelse
        @include('hr.rewards.partials.pager', ['rows' => $scheduled])
    </div>

    <div class="card" id="change-requests">
        <h2>Changes people asked for ({{ $changeRequests->total() }})</h2>
        <p class="meta">What people propose about their own file. Nothing changes on the file until it is approved. A request from someone in HR is decided by their manager.</p>
        @forelse ($changeRequests as $item)
            @include('hr.movements.partials.change-request-decision', ['item' => $item, 'from' => 'movements'])
            @unless ($loop->last)<hr>@endunless
        @empty
            <p class="muted">Nobody is waiting for a change.</p>
        @endforelse
        @include('hr.rewards.partials.pager', ['rows' => $changeRequests])
    </div>

    <div class="card" id="raise">
        <h2>Prepare a movement</h2>
        <form method="GET" action="{{ route('hr.movements.index') }}#raise">
            <div class="fields">
                <div class="field">
                    <label for="raise-member">Person</label>
                    <select id="raise-member" name="member" required>
                        <option value="">Choose a person</option>
                        @foreach ($people as $option)
                            <option value="{{ $option->id }}" @selected($member?->id === $option->id)>{{ $option->name }}{{ $option->is_active ? '' : ' (account disabled)' }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <button type="submit">{{ $member ? 'Choose another person' : 'Start' }}</button>
            <span class="meta">Someone else in HR prepares a movement about you.</span>
        </form>

        @if ($member)
            <h3>{{ $member->name }}</h3>
            <p class="meta">
                The form shows {{ $member->name }}'s file as it is today. Change only what moves; what you leave alone stays out of the movement.
                @if ($memberLeft) {{ $member->name }} has left: choose Rehire to bring them back. Their account is enabled again and their leaving details are cleared when the rehire is applied.@endif
            </p>
            <form method="POST" action="{{ route('hr.movements.store') }}">
                @csrf
                <input type="hidden" name="member" value="{{ $member->id }}">
                <div class="fields">
                    <div class="field">
                        <label for="mv-kind">Kind</label>
                        <select id="mv-kind" name="kind" required>
                            @foreach (EmployeeMovement::KINDS as $kind => $label)
                                @continue(($kind === 'rehire' && ! $memberLeft) || ($kind !== 'rehire' && ! $member->is_active))
                                <option value="{{ $kind }}" @selected(old('kind', $memberLeft ? 'rehire' : 'transfer') === $kind)>{{ $label }}{{ $kind === 'correction' ? ' (fixing a wrong entry)' : '' }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field"><label for="mv-from">In effect from</label><input id="mv-from" name="effective_on" type="date" value="{{ old('effective_on', $today->toDateString()) }}" required></div>
                    <div class="field"><label for="mv-reason">Why</label><input id="mv-reason" name="reason" maxlength="300" placeholder="What was decided, and by whom" value="{{ old('reason') }}" required></div>
                </div>
                <div class="fields">
                    <div class="field">
                        <label for="mv-company">Company or branch</label>
                        <select id="mv-company" name="company_id">
                            <option value="">Not placed</option>
                            @foreach ($companies as $option)
                                @continue($option->id !== ($current['company_id'] ?? null) && (! $option->is_active || ! $option->isConfirmed()))
                                <option value="{{ $option->id }}" @selected((int) $value('company_id') === $option->id)>{{ $option->name }} ({{ $option->country }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="mv-grade">Grade</label>
                        <select id="mv-grade" name="grade_id">
                            <option value="">No grade</option>
                            @foreach ($grades as $option)
                                @continue($option->id !== ($current['grade_id'] ?? null) && ! $option->is_active)
                                <option value="{{ $option->id }}" @selected((int) $value('grade_id') === $option->id)>{{ $option->code }} · {{ $option->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field"><label for="mv-designation">Designation</label><input id="mv-designation" name="designation" maxlength="120" value="{{ $value('designation') }}"></div>
                    <div class="field">
                        <label for="mv-type">Employment type</label>
                        <select id="mv-type" name="employment_type">
                            @foreach (EmployeeProfile::EMPLOYMENT_TYPES as $type => $label)
                                <option value="{{ $type }}" @selected($value('employment_type') === $type)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="mv-cost-centre">Cost centre</label>
                        <select id="mv-cost-centre" name="cost_centre_id">
                            <option value="">None</option>
                            @foreach ($costCentres as $option)
                                @continue($option->id !== ($current['cost_centre_id'] ?? null) && ! $option->is_active)
                                <option value="{{ $option->id }}" @selected((int) $value('cost_centre_id') === $option->id)>{{ $option->code }} · {{ $option->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    @if ($positions->isNotEmpty())
                        <div class="field">
                            <label for="mv-position">Position</label>
                            <select id="mv-position" name="position_id">
                                <option value="">None</option>
                                @foreach ($positions as $option)
                                    <option value="{{ $option['id'] }}" @selected((int) $value('position_id') === $option['id'])>{{ $option['label'] }} ({{ $option['free'] }} free)</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    <div class="field">
                        <label for="mv-department">Department</label>
                        <select id="mv-department" name="department_id">
                            <option value="">None</option>
                            @foreach ($departments as $option)
                                <option value="{{ $option->id }}" @selected((int) $value('department_id') === $option->id)>{{ $option->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    @foreach (['reports_to_id' => 'Reports to', 'dotted_line_id' => 'Also answers to', 'hr_partner_id' => 'HR partner'] as $field => $label)
                        <div class="field">
                            <label for="mv-{{ $field }}">{{ $label }}</label>
                            <select id="mv-{{ $field }}" name="{{ $field }}">
                                <option value="">Nobody</option>
                                @foreach ($staff as $option)
                                    @continue($option->id === $member->id)
                                    <option value="{{ $option->id }}" @selected((int) $value($field) === $option->id)>{{ $option->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endforeach
                </div>
                @if ($seesMemberPay)
                <details class="hr-action" @if (old('pay_basic')) open @endif>
                    <summary>New pay from that date</summary>
                    <p class="meta">
                        Leave blank when pay does not change. The figures are kept encrypted and are seen only by HR and {{ $member->name }}.
                        @if ($currentPay) Pay today is {{ \App\Hr\Movements\History::payLine($currentPay->only(['currency', 'basic', 'housing', 'transport', 'other'])) }}.@else No pay is recorded yet.@endif
                    </p>
                    <div class="fields">
                        <div class="field"><label for="mv-pay-currency">Currency, three-letter code</label><input id="mv-pay-currency" name="pay_currency" minlength="3" maxlength="3" value="{{ old('pay_currency', $currentPay?->currency ?? 'USD') }}"></div>
                        @foreach (['basic' => 'Basic', 'housing' => 'Housing', 'transport' => 'Transport', 'other' => 'Other'] as $part => $label)
                            <div class="field"><label for="mv-pay-{{ $part }}">{{ $label }}, a month</label><x-hr.money-input id="mv-pay-{{ $part }}" name="pay_{{ $part }}" :value="old('pay_'.$part)" :currency="null" currency-from="#mv-pay-currency" /></div>
                        @endforeach
                    </div>
                </details>
                @else
                    <p class="meta">Pay is left out: your HR access does not include {{ $member->name }}'s pay.</p>
                @endif
                @if ($memberLeft)
                    <p><label><input type="checkbox" name="new_employee_no" value="1" @checked(old('new_employee_no'))> Give them a new employee number{{ $member->employeeProfile?->employee_no ? ' and keep '.$member->employeeProfile->employee_no.' as their earlier number' : '' }}</label></p>
                @endif
                <button type="submit" class="primary">Send for approval</button>
            </form>
        @endif
    </div>

    <div class="card" id="applied">
        <h2>Recently applied</h2>
        @forelse ($applied as $row)
            @include('hr.movements.partials.movement', ['row' => $row])
            @unless ($loop->last)<hr>@endunless
        @empty
            <p class="muted">No movement has been applied yet.</p>
        @endforelse
        @include('hr.rewards.partials.pager', ['rows' => $applied])
    </div>
</x-layouts.app>
