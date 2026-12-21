<?php

namespace App\Hr\Access;

use App\Audit\AuditLogger;
use App\Auth\Permissions;
use App\Auth\Role;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\User;
use App\Team\Departments;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Hands out and takes back HR access: which part of the group each HR person looks after, and what each country or
 * general manager may read. Only HR for the whole group does this, and every change is audited.
 *
 * Two traps are refused. Somebody whose role does HR and who holds no entry looks after the whole group, so removing
 * a person's last entry could widen what they reach instead of narrowing it. And a change that would leave nobody but
 * administrators looking after the whole group is refused, as is removing your own whole-group entry.
 */
final class AccessGrants
{
    public function __construct(
        private readonly HrAccess $access,
        private readonly HrScopes $scopes,
        private readonly Permissions $permissions,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Gives a person HR work or a read-only view over the whole group, a country or a company with its branches.
     *
     * @param  array{capability?: string|null, level?: string|null, country?: string|null, company_id?: int|string|null, sees_pay?: bool|int|string|null}  $input
     */
    public function grant(User $holder, array $input, User $actor): HrAccessGrant
    {
        $this->access->authorizeGroup($actor);

        $capability = (string) ($input['capability'] ?? '');
        $level = (string) ($input['level'] ?? '');

        if (! array_key_exists($capability, HrAccessGrant::CAPABILITIES)) {
            throw new LeaveDenied('Choose HR or a manager who only reads.');
        }

        if (! array_key_exists($level, HrAccessGrant::LEVELS)) {
            throw new LeaveDenied('Choose the whole group, one country or one company.');
        }

        if (! $holder->is_active || ! Departments::staff(User::query())->whereKey($holder->id)->exists()) {
            throw new LeaveDenied($holder->name.' is not active staff.');
        }

        if ($holder->role === Role::Administrator) {
            throw new LeaveDenied($holder->name.' is an administrator and already sees the whole group.');
        }

        $country = null;
        $companyId = null;

        if ($level === HrAccessGrant::COUNTRY) {
            $country = strtoupper(trim((string) ($input['country'] ?? '')));

            if (preg_match('/^[A-Z]{2}$/', $country) !== 1 || ! HrCompany::query()->where('country', $country)->exists()) {
                throw new LeaveDenied('Choose a country that one of your companies is in.');
            }
        }

        if ($level === HrAccessGrant::COMPANY) {
            $companyId = (int) ($input['company_id'] ?? 0);

            if ($companyId === 0 || ! HrCompany::query()->whereKey($companyId)->exists()) {
                throw new LeaveDenied('Choose the company or branch.');
            }
        }

        $duplicate = HrAccessGrant::query()
            ->where('user_id', $holder->id)
            ->where('capability', $capability)
            ->where('level', $level)
            ->when($country === null, fn ($query) => $query->whereNull('country'), fn ($query) => $query->where('country', $country))
            ->when($companyId === null, fn ($query) => $query->whereNull('company_id'), fn ($query) => $query->where('company_id', $companyId))
            ->exists();

        if ($duplicate) {
            throw new LeaveDenied($holder->name.' already has this entry.');
        }

        return $this->keepingGroupHr(function () use ($holder, $capability, $level, $country, $companyId, $input, $actor): HrAccessGrant {
            $grant = HrAccessGrant::query()->create([
                'user_id' => $holder->id,
                'capability' => $capability,
                'level' => $level,
                'country' => $country,
                'company_id' => $companyId,
                'sees_pay' => filter_var($input['sees_pay'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'created_by' => $actor->id,
            ]);

            $this->audit->record('hr_access_granted', $actor, 'user', $holder->id, null, $this->facts($grant));

            return $grant;
        });
    }

    /** Takes an entry away. */
    public function revoke(HrAccessGrant $grant, User $actor): void
    {
        $this->access->authorizeGroup($actor);
        $holder = $grant->user()->firstOrFail();
        $isGroupHr = $grant->capability === HrAccessGrant::HR && $grant->level === HrAccessGrant::GROUP;

        if ($isGroupHr && $holder->id === $actor->id) {
            throw new LeaveDenied('You cannot remove your own whole-group HR entry. Ask another person who does HR for the whole group.');
        }

        $isLast = ! HrAccessGrant::query()->where('user_id', $holder->id)->whereKeyNot($grant->id)->exists();
        $roleDoesHr = $holder->role instanceof Role && $this->permissions->roleHas($holder->role, HrAccess::PERMISSION);

        if ($isLast && $roleDoesHr && ! $isGroupHr && $holder->role !== Role::Administrator) {
            throw new LeaveDenied('This is '.$holder->name.'\'s last entry, and their role does HR, so removing it would let them look after the whole group. Add their new entry first, or change their role on Team.');
        }

        $this->keepingGroupHr(function () use ($grant, $holder, $actor): void {
            $facts = $this->facts($grant);
            $grant->delete();
            $this->audit->record('hr_access_revoked', $actor, 'user', $holder->id, $facts, null);
        });
    }

    /** What an entry covers, in words: "Whole group", "Country AE", or the company's name. */
    public function describe(HrAccessGrant $grant): string
    {
        return match ($grant->level) {
            HrAccessGrant::GROUP => 'Whole group',
            HrAccessGrant::COUNTRY => 'Country '.$grant->country,
            default => $grant->company?->name ?? 'A company that no longer exists',
        };
    }

    /**
     * Active people whose role does HR and who hold no entry, so they look after the whole group. Administrators are
     * left out: they always see everything.
     *
     * @return Collection<int, User>
     */
    public function wholeGroupWithoutEntries(): Collection
    {
        $roles = array_values(array_map(
            fn (Role $role): string => $role->value,
            array_filter(Role::cases(), fn (Role $role): bool => $role !== Role::Administrator && $this->permissions->roleHas($role, HrAccess::PERMISSION)),
        ));

        return Departments::staff(User::query())
            ->whereIn('role', $roles)
            ->whereNotIn('id', HrAccessGrant::query()->select('user_id'))
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * Runs a change and undoes it when it leaves nobody but administrators looking after the whole group, where
     * somebody else did before.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $change
     * @return TResult
     */
    private function keepingGroupHr(callable $change): mixed
    {
        $before = $this->groupHrCount();

        try {
            return DB::transaction(function () use ($change, $before): mixed {
                $result = $change();
                $this->scopes->forget();

                if ($before > 0 && $this->groupHrCount() === 0) {
                    throw new LeaveDenied('That would leave nobody but administrators looking after the whole group. Give someone else whole-group HR first.');
                }

                return $result;
            });
        } finally {
            $this->scopes->forget();
        }
    }

    /** Active people other than administrators who do HR for the whole group. */
    private function groupHrCount(): int
    {
        return $this->scopes->hrPeopleFor()
            ->filter(fn (User $user): bool => $user->role !== Role::Administrator && $this->scopes->managed($user)->isAll())
            ->count();
    }

    /** @return array<string, mixed> */
    private function facts(HrAccessGrant $grant): array
    {
        return $grant->only(['id', 'capability', 'level', 'country', 'company_id', 'sees_pay']);
    }
}
