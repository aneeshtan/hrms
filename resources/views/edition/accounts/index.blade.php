<x-layouts.app title="Staff accounts">
    @include('hr.partials.nav', ['hrLinks' => false])
    <p class="muted">Everyone who signs in. Add a person and send them their setup link; they choose a password and set up their authenticator from it.</p>

    @if ($setupUrl)
        <div class="card" role="status">
            <h2>Setup link for {{ $setupName }}</h2>
            <p class="meta">Copy it now and send it to {{ $setupName }} yourself. It is shown only this once and stops working after {{ $setupHours }} hours.</p>
            <input type="text" readonly value="{{ $setupUrl }}" aria-label="Setup link for {{ $setupName }}">
        </div>
    @endif

    <div class="card">
        <h2>Add a person</h2>
        <form method="POST" action="{{ route('hr.accounts.store') }}">
            @csrf
            <div class="fields">
                <div class="field">
                    <label for="account-name">Full name</label>
                    <input id="account-name" name="name" maxlength="100" required value="{{ old('name') }}">
                </div>
                <div class="field">
                    <label for="account-email">Work email</label>
                    <input id="account-email" name="email" type="email" maxlength="191" required value="{{ old('email') }}">
                </div>
                <div class="field">
                    <label for="account-role">Role</label>
                    <select id="account-role" name="role" required>
                        @foreach ($roles as $role)
                            <option value="{{ $role->value }}" @selected(old('role', \App\Auth\Role::Employee->value) === $role->value)>{{ $role->label() }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <button type="submit" class="primary">Add and get a setup link</button>
        </form>
    </div>

    <div class="card">
        <h2>{{ $status === 'active' ? 'People' : 'Disabled accounts' }}</h2>
        <form method="GET" action="{{ route('hr.accounts.index') }}" class="fields" role="search">
            <div class="field">
                <label for="account-search">Search by name or email</label>
                <input id="account-search" name="q" type="search" value="{{ $search }}">
            </div>
            <div class="field">
                <label for="account-status">Show</label>
                <select id="account-status" name="status">
                    <option value="active" @selected($status === 'active')>Active accounts</option>
                    <option value="disabled" @selected($status === 'disabled')>Disabled accounts</option>
                </select>
            </div>
            <div class="field"><button type="submit">Search</button></div>
        </form>

        @if ($people->isEmpty())
            <p class="muted">{{ $search !== '' ? 'Nobody matches that search.' : 'No accounts here.' }}</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Department</th><th>Reports to</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($people as $person)
                            <tr>
                                <td><a href="{{ route('hr.accounts.edit', $person) }}">{{ $person->name }}</a></td>
                                <td>{{ $person->email }}</td>
                                <td>{{ $person->role?->label() }}</td>
                                <td>{{ $person->department?->name ?? '—' }}</td>
                                <td>{{ $person->reportsTo?->name ?? '—' }}</td>
                                <td>
                                    @if ($person->is_active)
                                        @unless ($person->is(auth()->user()) || $person->role === \App\Auth\Role::Administrator)
                                            <form method="POST" action="{{ route('hr.accounts.disable', $person) }}" data-confirm="Disable {{ $person->name }}? They are signed out and cannot sign in until the account is enabled again.">
                                                @csrf
                                                <button type="submit">Disable</button>
                                            </form>
                                        @endunless
                                    @else
                                        <form method="POST" action="{{ route('hr.accounts.enable', $person) }}">
                                            @csrf
                                            <button type="submit">Enable</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $people->links() }}
        @endif
    </div>

    <div class="card">
        <h2>Departments</h2>
        @if ($departments->isNotEmpty())
            <div class="scroll">
                <table>
                    <thead><tr><th>Department</th><th>People</th><th>Rename</th></tr></thead>
                    <tbody>
                        @foreach ($departments as $department)
                            <tr>
                                <td>{{ $department->name }}</td>
                                <td>{{ $department->members_count }}</td>
                                <td>
                                    <form method="POST" action="{{ route('hr.accounts.departments.update', $department) }}">
                                        @csrf
                                        @method('PUT')
                                        <label class="sr-only" for="department-{{ $department->id }}">New name for {{ $department->name }}</label>
                                        <input id="department-{{ $department->id }}" name="name" maxlength="100" required value="{{ $department->name }}">
                                        <button type="submit">Rename</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="muted">No departments yet.</p>
        @endif
        <form method="POST" action="{{ route('hr.accounts.departments.store') }}">
            @csrf
            <div class="fields">
                <div class="field">
                    <label for="department-new">New department</label>
                    <input id="department-new" name="name" maxlength="100" required>
                </div>
                <div class="field"><button type="submit">Add department</button></div>
            </div>
        </form>
    </div>
</x-layouts.app>
