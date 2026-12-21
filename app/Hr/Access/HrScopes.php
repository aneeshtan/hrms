<?php

namespace App\Hr\Access;

use App\Auth\Permissions;
use App\Auth\Role;
use App\Hr\HrAccess;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\User;
use App\Team\Departments;
use Illuminate\Support\Collection;

/**
 * Works out whose people each person reaches for HR. The rule, in one place:
 *
 * - An administrator reaches the whole group.
 * - Someone whose role holds Manage HR and who has no grant reaches the whole group, so one company needs no set-up.
 * - Anyone with grants reaches exactly what the grants name: the group, a country (every company and branch in it), or
 *   a company with its branches. "hr" grants are managed; "viewer" grants are read only; pay follows the grants that
 *   say so.
 *
 * Answers are remembered for the request; saving or deleting a grant forgets them.
 */
final class HrScopes
{
    /** @var array<string, array{managed: Scope, visible: Scope, pay: Scope}> Keyed by person, role and active flag. */
    private array $resolved = [];

    /** @var Collection<int, HrCompany>|null */
    private ?Collection $companies = null;

    /** @var Collection<int, User>|null */
    private ?Collection $hrHolders = null;

    public function __construct(private readonly Permissions $permissions) {}

    /** The people this person does HR work for. */
    public function managed(User $user): Scope
    {
        return $this->resolve($user)['managed'];
    }

    /** The people this person may read: those they manage for HR, and those a viewer grant opens. */
    public function visible(User $user): Scope
    {
        return $this->resolve($user)['visible'];
    }

    /** The people whose pay and bank details this person may read. */
    public function pay(User $user): Scope
    {
        return $this->resolve($user)['pay'];
    }

    /** Whether the person does HR work for anyone at all. This is what the Manage HR ability answers. */
    public function isHr(User $user): bool
    {
        return ! $this->managed($user)->isEmpty();
    }

    /** Whether the person reads anyone through a grant without doing HR work: a country or general manager. */
    public function isViewer(User $user): bool
    {
        return ! $this->isHr($user) && ! $this->visible($user)->isEmpty();
    }

    /**
     * The companies and branches the person may pick from on HR pages: all of them, or those in their scope.
     *
     * @return Collection<int, HrCompany>
     */
    public function companiesFor(User $user, bool $managedOnly = true): Collection
    {
        $scope = $managedOnly ? $this->managed($user) : $this->visible($user);

        return $this->companies()->filter(fn (HrCompany $company): bool => $scope->coversCompany($company->id))->sortBy('name')->values();
    }

    /**
     * The HR people who look after a person (or everyone doing HR, when no person is given): the active staff whose
     * managed scope covers them, the person's HR partner first. Administrators are told only when nobody else covers
     * the person, unless asked for.
     *
     * @return Collection<int, User>
     */
    public function hrPeopleFor(?User $about = null, bool $withAdministrators = false): Collection
    {
        $holders = $this->hrHolders()
            ->filter(fn (User $user): bool => $about === null ? $this->isHr($user) : $this->managed($user)->covers($about));
        $dedicated = $holders->reject(fn (User $user): bool => $user->role === Role::Administrator);
        $people = $dedicated->isNotEmpty() && ! $withAdministrators ? $dedicated : $holders;
        $partnerId = $about?->employeeProfile?->hr_partner_id;

        return $people->sortBy(fn (User $user): int => $user->id === $partnerId ? 0 : 1)->values();
    }

    /**
     * The HR people who look after a company or branch, for records that carry a company instead of a person.
     *
     * @return Collection<int, User>
     */
    public function hrPeopleForCompany(?int $companyId, bool $withAdministrators = false): Collection
    {
        $holders = $this->hrHolders()->filter(fn (User $user): bool => $this->managed($user)->coversCompany($companyId));
        $dedicated = $holders->reject(fn (User $user): bool => $user->role === Role::Administrator);

        return ($dedicated->isNotEmpty() && ! $withAdministrators ? $dedicated : $holders)->values();
    }

    /**
     * The part of the group one grant-shaped limit reaches, for something other than a person (an API client, a webhook
     * endpoint): the whole group, every company and branch in a country, or a company with its branches. Read as a
     * grant would be, so a company added to the country later is covered too.
     */
    public function ofLimit(string $level, ?string $country, ?int $companyId): Scope
    {
        $grant = new HrAccessGrant;
        $grant->forceFill(['level' => $level, 'country' => $country, 'company_id' => $companyId]);

        return $this->union(collect([$grant]));
    }

    /** Drops what is remembered, after grants or companies change. */
    public function forget(): void
    {
        $this->resolved = [];
        $this->companies = null;
        $this->hrHolders = null;
    }

    /** @return array{managed: Scope, visible: Scope, pay: Scope} */
    private function resolve(User $user): array
    {
        $key = $user->id.'|'.($user->role instanceof Role ? $user->role->value : '').'|'.(int) $user->is_active;

        if (isset($this->resolved[$key])) {
            return $this->resolved[$key];
        }

        $nobody = Scope::nobody();
        $everyone = Scope::everyone();

        if (! $user->is_active) {
            return $this->resolved[$key] = ['managed' => $nobody, 'visible' => $nobody, 'pay' => $nobody];
        }

        if ($user->role === Role::Administrator) {
            return $this->resolved[$key] = ['managed' => $everyone, 'visible' => $everyone, 'pay' => $everyone];
        }

        $grants = HrAccessGrant::query()->where('user_id', $user->id)->get();

        if ($grants->isEmpty()) {
            $scope = $this->permissions->userCan($user, HrAccess::PERMISSION) ? $everyone : $nobody;

            return $this->resolved[$key] = ['managed' => $scope, 'visible' => $scope, 'pay' => $scope];
        }

        return $this->resolved[$key] = [
            'managed' => $this->union($grants->where('capability', HrAccessGrant::HR)),
            'visible' => $this->union($grants),
            'pay' => $this->union($grants->where('sees_pay', true)),
        ];
    }

    /** @param  Collection<int, HrAccessGrant>  $grants */
    private function union(Collection $grants): Scope
    {
        if ($grants->contains('level', HrAccessGrant::GROUP)) {
            return Scope::everyone();
        }

        $ids = [];

        foreach ($grants as $grant) {
            if ($grant->level === HrAccessGrant::COUNTRY && $grant->country !== null) {
                array_push($ids, ...$this->companies()->where('country', $grant->country)->keys()->all());
            }

            if ($grant->level === HrAccessGrant::COMPANY && $grant->company_id !== null) {
                array_push($ids, ...$this->withBranches($grant->company_id));
            }
        }

        return new Scope(false, array_values(array_unique($ids)));
    }

    /**
     * A company with every branch under it, however deep.
     *
     * @return list<int>
     */
    private function withBranches(int $companyId): array
    {
        $ids = [];
        $queue = [$companyId];

        while ($queue !== []) {
            $id = array_shift($queue);

            if (in_array($id, $ids, true) || ! $this->companies()->has($id)) {
                continue;
            }

            $ids[] = $id;
            array_push($queue, ...$this->companies()->where('parent_id', $id)->keys()->all());
        }

        return $ids;
    }

    /** @return Collection<int, HrCompany> */
    private function companies(): Collection
    {
        return $this->companies ??= HrCompany::query()->get(['id', 'name', 'kind', 'parent_id', 'country', 'currency', 'status', 'is_active'])->keyBy('id');
    }

    /**
     * Active staff who could do HR for someone: roles holding Manage HR, and anyone with an "hr" grant. Two small
     * queries, whatever the size of the group.
     *
     * @return Collection<int, User>
     */
    private function hrHolders(): Collection
    {
        if ($this->hrHolders !== null) {
            return $this->hrHolders;
        }

        $roles = array_values(array_map(
            fn (Role $role): string => $role->value,
            array_filter(Role::cases(), fn (Role $role): bool => $this->permissions->roleHas($role, HrAccess::PERMISSION)),
        ));
        $granted = HrAccessGrant::query()->where('capability', HrAccessGrant::HR)->distinct()->pluck('user_id');

        return $this->hrHolders = Departments::staff(User::query())
            ->where(fn ($people) => $people->whereIn('role', $roles)->orWhereIn('id', $granted))
            ->with('employeeProfile')
            ->orderBy('name')
            ->get()
            ->filter(fn (User $user): bool => $this->isHr($user))
            ->values();
    }
}
