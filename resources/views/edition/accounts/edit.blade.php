<x-layouts.app :title="$person->name">
    @include('hr.partials.nav', ['hrLinks' => false])
    <p class="muted"><a href="{{ route('hr.accounts.index') }}">Staff accounts</a> · {{ $person->email }} · {{ $person->is_active ? 'Active' : 'Disabled' }}</p>

    <div class="card">
        <h2>Role, department and manager</h2>
        <form method="POST" action="{{ route('hr.accounts.update', $person) }}">
            @csrf
            @method('PUT')
            <div class="fields">
                <div class="field">
                    <label for="account-role">Role</label>
                    <select id="account-role" name="role" required @disabled($person->is(auth()->user()))>
                        @foreach ($roles as $role)
                            <option value="{{ $role->value }}" @selected(old('role', $person->role?->value) === $role->value)>{{ $role->label() }}</option>
                        @endforeach
                    </select>
                    @if ($person->is(auth()->user()))
                        <input type="hidden" name="role" value="{{ $person->role?->value }}">
                        <span class="meta">Another administrator can change your own role.</span>
                    @else
                        <span class="meta">{{ $person->role?->accessSummary() }}</span>
                    @endif
                </div>
                <div class="field">
                    <label for="account-department">Department</label>
                    <select id="account-department" name="department_id">
                        <option value="">None</option>
                        @foreach ($departments as $department)
                            <option value="{{ $department->id }}" @selected((string) old('department_id', $person->department_id) === (string) $department->id)>{{ $department->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="account-manager">Reports to</label>
                    <select id="account-manager" name="reports_to_id">
                        <option value="">Nobody</option>
                        @foreach ($managers as $manager)
                            <option value="{{ $manager->id }}" @selected((string) old('reports_to_id', $person->reports_to_id) === (string) $manager->id)>{{ $manager->name }}</option>
                        @endforeach
                    </select>
                    <span class="meta">Their manager approves their leave and sees their HR records.</span>
                </div>
            </div>
            <button type="submit" class="primary">Save</button>
        </form>
    </div>

    @unless ($person->is(auth()->user()))
        <div class="card">
            <h2>Sign-in</h2>
            @if ($person->is_active)
                @if ($person->role === \App\Auth\Role::Administrator)
                    <p class="muted">Administrator accounts cannot be disabled. Change the role first.</p>
                @else
                    <form method="POST" action="{{ route('hr.accounts.disable', $person) }}" data-confirm="Disable {{ $person->name }}? They are signed out and cannot sign in until the account is enabled again.">
                        @csrf
                        <button type="submit">Disable this account</button>
                        <span class="meta">They are signed out everywhere. Their HR records are kept.</span>
                    </form>
                @endif
            @else
                <form method="POST" action="{{ route('hr.accounts.enable', $person) }}">
                    @csrf
                    <button type="submit">Enable this account</button>
                </form>
            @endif
        </div>
    @endunless
</x-layouts.app>
