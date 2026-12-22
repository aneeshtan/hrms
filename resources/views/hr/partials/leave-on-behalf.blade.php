{{-- HR asks for leave for someone who cannot ask themselves, and follows what happened to it. --}}
@php
    use App\Hr\LeaveDesk;
    use App\Hr\LeaveStatus;

    $typed = old('behalf');
    $typedPerson = is_numeric($typed['user_id'] ?? null) ? \App\Models\User::query()->whereKey((int) $typed['user_id'])->value('name') : null;
@endphp
<div class="card" id="on-behalf">
    <h2>Leave for someone who cannot ask</h2>
    <p class="muted">For an emergency, when the employee cannot use HR Centre themselves. Their manager approves it, and the employee is told.</p>
    <details class="hr-action" @if ($typed !== null) open @endif>
        <summary>Ask for leave for an employee</summary>
        <form method="POST" action="{{ route('hr.leave.behalf') }}" enctype="multipart/form-data">
            @csrf
            <div class="fields">
                <div class="field">
                    @include('hr.partials.person-picker', ['name' => 'behalf[user_id]', 'id' => 'behalf-person', 'label' => 'Employee', 'value' => $typedPerson !== null ? (int) $typed['user_id'] : null, 'valueName' => $typedPerson ?? '', 'scope' => 'managed', 'required' => true, 'exclude' => auth()->id(), 'placeholder' => 'Type a name or employee no.'])
                </div>
                <div class="field">
                    <label for="behalf-type">Kind of leave</label>
                    <select id="behalf-type" name="behalf[type]" required data-no-search>
                        @foreach ($behalf['types'] as $key => $label)
                            <option value="{{ $key }}" @selected(($typed['type'] ?? null) === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <span class="meta">If this kind is not open to the employee, you are told when you send it.</span>
                </div>
            </div>
            <div class="fields">
                <div class="field"><label for="behalf-start">First day</label><input id="behalf-start" name="behalf[starts_on]" type="date" required value="{{ $typed['starts_on'] ?? '' }}"></div>
                <div class="field"><label for="behalf-end">Last day</label><input id="behalf-end" name="behalf[ends_on]" type="date" required value="{{ $typed['ends_on'] ?? '' }}"></div>
            </div>
            <p><label><input type="checkbox" name="behalf[half_day]" value="1" @checked($typed['half_day'] ?? false)> Half day (one date only)</label></p>
            <div class="fields">
                <div class="field"><label for="behalf-reason">What happened</label><input id="behalf-reason" name="behalf[reason]" maxlength="500" required value="{{ $typed['reason'] ?? '' }}" placeholder="e.g. admitted to hospital this morning"><span class="meta">The employee, their manager and HR can read this.</span></div>
                <div class="field">
                    @include('hr.partials.person-picker', ['name' => 'behalf[replacement_id]', 'id' => 'behalf-cover', 'label' => 'Who covers for them (optional)', 'value' => $typed['replacement_id'] ?? null, 'valueName' => '', 'scope' => 'all', 'placeholder' => 'Type a colleague\'s name'])
                </div>
                <div class="field"><label for="behalf-attachment">Supporting document, if you have it (PDF, JPG or PNG)</label><input id="behalf-attachment" name="behalf[attachment]" type="file" accept=".pdf,.jpg,.jpeg,.png"><span class="meta">You can send the request without it.</span></div>
            </div>
            <p><button type="submit" class="primary">Send for approval</button> <span class="meta">Goes to the employee's manager, or to HR when they have none.</span></p>
        </form>
    </details>
    @if ($behalf['sent']->isNotEmpty())
        <h3>Sent by HR</h3>
        <div class="scroll">
            <table>
                <thead><tr><th>Person</th><th>Leave</th><th>Dates</th><th>Days</th><th>Asked by</th><th>Status</th><th></th></tr></thead>
                <tbody>
                    @foreach ($behalf['sent'] as $request)
                        <tr>
                            <td>{{ $request->user->name }}</td>
                            <td>{{ $request->type->label() }}</td>
                            <td>{{ $request->period() }}</td>
                            <td>{{ LeaveDesk::days($request->days) }}</td>
                            <td>{{ $request->requester->name }}</td>
                            <td>
                                <span class="pill pill-{{ $request->status->tone() }}">{{ $request->status->label() }}</span>
                                @if ($request->status === LeaveStatus::Pending)<br><span class="meta">With {{ $request->user->reportsTo?->is_active ? $request->user->reportsTo->name : 'HR or an administrator' }}</span>@elseif ($request->decider)<br><span class="meta">By {{ $request->decider->name }}{{ $request->decision_note ? ': '.$request->decision_note : '' }}</span>@endif
                            </td>
                            <td>
                                @if ($request->status === LeaveStatus::Pending && $request->user_id !== auth()->id())
                                    <form method="POST" action="{{ route('hr.leave.cancel', $request) }}" data-confirm="Cancel this leave for {{ $request->user->name }}?">
                                        @csrf @method('DELETE')
                                        <input type="hidden" name="from" value="on-behalf">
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
