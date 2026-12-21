<?php

namespace App\Http\Controllers\Edition;

use App\Auth\Role;
use App\Hr\Org\ReportingLines;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\User;
use App\Team\Departments;
use App\Team\TeamActionDenied;
use App\Team\TeamMembers;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Staff accounts: the list of everyone who signs in,
 * adding a person with a one-time setup link, disabling and enabling them, and their role, department and manager,
 * plus adding and renaming departments. Every change goes through the team services (TeamMembers,
 * Departments, ReportingLines), which audit it. Needs manage_team.
 */
class StaffAccountsController extends Controller
{
    private const PER_PAGE = 50;

    public function index(Request $request): View
    {
        $this->authorizeManager($request);

        $search = trim((string) $request->query('q', ''));
        $status = $request->query('status') === 'disabled' ? 'disabled' : 'active';

        $people = User::query()
            ->with(['department:id,name', 'reportsTo:id,name'])
            ->whereNot('role', Role::MachineService->value)
            ->where('is_active', $status === 'active')
            ->when($search !== '', function ($query) use ($search): void {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search)).'%';
                $query->where(fn ($inner) => $inner->whereRaw('lower(name) like ?', [$like])->orWhereRaw('lower(email) like ?', [$like]));
            })
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return view('edition.accounts.index', [
            'people' => $people,
            'search' => $search,
            'status' => $status,
            'roles' => $this->rolesFor($request->user()),
            'departments' => Department::query()->active()->ordered()->withCount(['members' => fn ($query) => $query->where('is_active', true)])->get(),
            'setupUrl' => $request->session()->get('accounts.setup_url'),
            'setupName' => $request->session()->get('accounts.setup_name'),
            'setupHours' => (int) config('hr.auth.setup_link_hours', 72),
        ]);
    }

    public function store(Request $request, TeamMembers $members): RedirectResponse
    {
        $this->authorizeManager($request);
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);

        $values = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:191', Rule::unique('users', 'email')],
            'role' => ['bail', 'required', $this->offeredRole($request->user())],
        ], ['email.unique' => 'Someone already has an account with this email.']);

        try {
            $added = $members->add($values['name'], $values['email'], Role::from($values['role']), $request->user());
        } catch (TeamActionDenied $denied) {
            return back()->withInput()->with('error', $denied->getMessage());
        }

        return redirect()->route('hr.accounts.index')
            ->with('status', "{$added['user']->name} is added. Send them the setup link below; it is shown only once.")
            ->with('accounts.setup_url', $added['setup_url'])
            ->with('accounts.setup_name', $added['user']->name);
    }

    public function edit(Request $request, User $user): View
    {
        $this->authorizeManager($request);
        abort_if($user->role?->isMachine() ?? false, 404);

        return view('edition.accounts.edit', [
            'person' => $user->load(['department:id,name', 'reportsTo:id,name']),
            'roles' => $this->rolesFor($request->user(), $user->role),
            'departments' => Department::query()->active()->ordered()->get(['id', 'name']),
            'managers' => User::query()->where('is_active', true)->whereKeyNot($user->id)
                ->whereNot('role', Role::MachineService->value)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** Saves role, department and manager; each one that changed goes through its own service and audit entry. */
    public function update(Request $request, User $user, TeamMembers $members, Departments $departments, ReportingLines $lines): RedirectResponse
    {
        $this->authorizeManager($request);
        abort_if($user->role?->isMachine() ?? false, 404);

        $values = $request->validate([
            'role' => ['bail', 'required', $this->offeredRole($request->user(), $user->role)],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->whereNull('archived_at')],
            'reports_to_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true), Rule::notIn([$user->id])],
        ]);

        $role = Role::from($values['role']);
        $department = isset($values['department_id']) ? Department::query()->find($values['department_id']) : null;
        $manager = isset($values['reports_to_id']) ? User::query()->find($values['reports_to_id']) : null;

        try {
            DB::transaction(function () use ($user, $role, $department, $manager, $members, $departments, $lines, $request): void {
                if ($user->role !== $role) {
                    $members->changeRole($user, $role, $request->user());
                }
                if ($user->department_id !== $department?->id) {
                    $departments->move($user, $department, $request->user());
                }
                if ($user->reports_to_id !== $manager?->id) {
                    $lines->setReportsTo($user, $manager, $request->user());
                }
            });
        } catch (TeamActionDenied $denied) {
            return back()->withInput()->with('error', $denied->getMessage());
        }

        return redirect()->route('hr.accounts.edit', $user)->with('status', "{$user->name}'s account is saved.");
    }

    public function disable(Request $request, User $user, TeamMembers $members): RedirectResponse
    {
        $this->authorizeManager($request);

        try {
            $members->disable($user, $request->user());
        } catch (TeamActionDenied $denied) {
            return back()->with('error', $denied->getMessage());
        }

        return back()->with('status', "{$user->name} is disabled and signed out. They cannot sign in until the account is enabled again.");
    }

    public function enable(Request $request, User $user, TeamMembers $members): RedirectResponse
    {
        $this->authorizeManager($request);
        abort_if($user->role?->isMachine() ?? false, 404);

        try {
            $members->enable($user, $request->user());
        } catch (TeamActionDenied $denied) {
            return back()->with('error', $denied->getMessage());
        }

        return back()->with('status', "{$user->name} can sign in again.");
    }

    public function storeDepartment(Request $request, Departments $departments): RedirectResponse
    {
        $this->authorizeManager($request);
        $name = $request->validate(['name' => ['required', 'string', 'max:100']])['name'];

        try {
            $department = $departments->create($name, $request->user());
        } catch (TeamActionDenied $denied) {
            return back()->withInput()->with('error', $denied->getMessage());
        }

        return redirect()->route('hr.accounts.index')->with('status', "{$department->name} is added.");
    }

    public function renameDepartment(Request $request, Department $department, Departments $departments): RedirectResponse
    {
        $this->authorizeManager($request);
        $name = $request->validate(['name' => ['required', 'string', 'max:100']])['name'];

        try {
            $departments->rename($department, $name, $request->user());
        } catch (TeamActionDenied $denied) {
            return back()->with('error', $denied->getMessage());
        }

        return redirect()->route('hr.accounts.index')->with('status', "The department is now called {$department->name}.");
    }

    private function authorizeManager(Request $request): void
    {
        abort_unless($request->user()?->can('manage_team') === true, 403);
    }

    /**
     * The roles this person may hand out: the roles offered, the administrator role only by an administrator, plus the
     * person's current role so saving a department or manager never forces a role change.
     *
     * @return list<Role>
     */
    private function rolesFor(User $actor, ?Role $current = null): array
    {
        $roles = array_values(array_filter(Role::offered(), fn (Role $role): bool => TeamMembers::mayAssign($role, $actor)));

        if ($current !== null && ! in_array($current, $roles, true)) {
            $roles[] = $current;
        }

        return $roles;
    }

    private function offeredRole(User $actor, ?Role $current = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($actor, $current): void {
            $role = Role::tryFrom((string) $value);
            if ($role === null || ! in_array($role, $this->rolesFor($actor, $current), true)) {
                $fail('Choose one of the roles listed.');
            }
        };
    }
}
