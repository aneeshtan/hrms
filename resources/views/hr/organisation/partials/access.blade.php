{{-- Who looks after which part of the group: HR people and managers who only read. Shown to HR for the whole group. --}}
@php use App\Models\HrAccessGrant; @endphp
<div class="card" id="hr-access">
    <h2>HR access ({{ $accessGrants->count() }})</h2>
    <p class="muted">Someone who does HR and has no entry here looks after the whole group. Adding an entry limits that person to what their entries name: the whole group, one country, or one company with its branches.</p>
    @if ($wholeGroupHr->isNotEmpty())
        <p class="meta">Looking after the whole group with no entry: {{ $wholeGroupHr->pluck('name')->join(', ') }}. Administrators always see everything.</p>
    @endif

    @if ($accessGrants->isEmpty())
        <p class="muted">No entries yet, so everyone who does HR looks after the whole group.</p>
    @else
        <div class="scroll">
            <table>
                <thead><tr><th>Person</th><th>Access</th><th>Looks after</th><th>Sees pay</th><th>Added by</th><th></th></tr></thead>
                <tbody>
                    @foreach ($accessGrants as $grant)
                        <tr>
                            <td>
                                {{ $grant->user?->name ?? '—' }}
                                @if ($grant->user && ! $grant->user->is_active)<span class="pill pill-gray">Not active</span>@endif
                            </td>
                            <td>{{ $grant->capability === HrAccessGrant::HR ? 'HR' : 'Reads only' }}</td>
                            <td>{{ $grantWhere[$grant->id] }}@if ($grant->level === HrAccessGrant::COMPANY && $grant->company) <span class="meta">({{ $grant->company->kind === 'branch' ? 'branch' : 'company' }}, {{ $grant->company->country }})</span>@endif</td>
                            <td>{{ $grant->sees_pay ? 'Yes' : 'No' }}</td>
                            <td>{{ $grantCreators[$grant->created_by] ?? '—' }} <span class="meta">{{ $grant->created_at?->format('j M Y') }}</span></td>
                            <td>
                                <form method="POST" action="{{ route('hr.organisation.access.destroy', $grant) }}" data-confirm="Remove {{ $grant->user?->name }}'s entry for {{ $grantWhere[$grant->id] }}?">
                                    @csrf @method('DELETE')
                                    <button type="submit">Remove</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <details class="hr-action" @if (old('user_id')) open @endif>
        <summary>Add an entry</summary>
        <form method="POST" action="{{ route('hr.organisation.access.store') }}">
            @csrf
            <div class="fields">
                <div class="field">
                    <label for="access-person">Person</label>
                    <select id="access-person" name="user_id" required>
                        <option value="">Choose…</option>
                        @foreach ($grantStaff as $option)
                            <option value="{{ $option->id }}" @selected((int) old('user_id') === $option->id)>{{ $option->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="access-capability">Access</label>
                    <select id="access-capability" name="capability" required>
                        @foreach (HrAccessGrant::CAPABILITIES as $value => $label)
                            <option value="{{ $value }}" @selected(old('capability', HrAccessGrant::HR) === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="access-level">Looks after</label>
                    <select id="access-level" name="level" required>
                        @foreach (HrAccessGrant::LEVELS as $value => $label)
                            <option value="{{ $value }}" @selected(old('level', HrAccessGrant::COUNTRY) === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="access-country">Country (for one country)</label>
                    <select id="access-country" name="country">
                        <option value="">—</option>
                        @foreach ($grantCountries as $code)
                            <option value="{{ $code }}" @selected(old('country') === $code)>{{ $code }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="access-company">Company or branch (for one company)</label>
                    <select id="access-company" name="company_id">
                        <option value="">—</option>
                        @foreach ($companies as $option)
                            <option value="{{ $option->id }}" @selected((int) old('company_id') === $option->id)>{{ $option->name }} ({{ $option->country }})</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <p><label><input type="checkbox" name="sees_pay" value="1" @checked(old('sees_pay'))> Sees pay and bank details of these people</label></p>
            <button type="submit" class="primary">Add entry</button>
        </form>
    </details>
</div>
