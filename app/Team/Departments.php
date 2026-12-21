<?php

namespace App\Team;

use App\Audit\AuditLogger;
use App\Auth\Role;
use App\Models\Department;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The departments an administrator defines on the Departments page: adding, renaming, ordering, archiving and
 * restoring them, choosing each one's head and placing people in them.
 *
 * A person belongs to one department at most (users.department_id); moving them is allowed and recorded. Someone with
 * a double role is also a shared member of other departments (department_shared_members): they keep their main
 * department, are never shared into it, and their KPIs count only there. A head is an active staff member who always
 * belongs to the department they head, so they head one department at most. A department can have a second head, who
 * leads it beside the first with their own team; only the organization chart treats them as a head. An archived department has no members, no
 * shared members and no head. Every change is checked and written to the audit log; a refused change
 * throws TeamActionDenied with a message for the administrator.
 */
final class Departments
{
    public const NAME_MIN = 2;

    public const NAME_MAX = 80;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Adds a department at the end of the list.
     *
     * @throws TeamActionDenied
     */
    public function create(string $name, User $actor): Department
    {
        $name = $this->validName($name, null);

        $department = DB::transaction(fn (): Department => Department::query()->create([
            'name' => $name,
            'sort_order' => $this->nextSortOrder(),
        ]));

        $this->audit->record('department_created', $actor, 'department', $department->id, null, $this->snapshotOf($department));

        return $department;
    }

    /**
     * @throws TeamActionDenied
     */
    public function rename(Department $department, string $name, User $actor): Department
    {
        $name = $this->validName($name, $department->id);

        if ($name === $department->name) {
            return $department;
        }

        $before = $this->snapshotOf($department);
        $department->forceFill(['name' => $name])->save();

        $this->audit->record('department_updated', $actor, 'department', $department->id, $before, $this->snapshotOf($department));

        return $department;
    }

    /**
     * Makes $head the department's head, placing them in it (from another department if need be); null leaves the
     * department without a head. A second head who becomes the head is no longer the second one; with a second head
     * in place, the department cannot be left without a first.
     *
     * @throws TeamActionDenied
     */
    public function setHead(Department $department, ?User $head, User $actor): Department
    {
        $this->assertActive($department, 'choosing its head');

        if ($head !== null) {
            $this->assertPlaceable($head);
            $this->assertNotHeadingAnother($head, $department);
        } elseif ($department->second_head_user_id !== null) {
            throw new TeamActionDenied("{$department->name} has a second head. Make them the head, or remove them as second head first.");
        }

        $before = $this->headsOf($department);
        $movedFrom = $head !== null && $head->department_id !== $department->id ? $head->department_id : null;

        DB::transaction(function () use ($department, $head): void {
            $department->forceFill([
                'head_user_id' => $head?->id,
                'second_head_user_id' => $head !== null && $department->second_head_user_id === $head->id ? null : $department->second_head_user_id,
            ])->save();

            if ($head !== null && $head->department_id !== $department->id) {
                $head->forceFill(['department_id' => $department->id])->save();
                $this->dropSharedPlaces($department, [$head->id]);
            }
        });

        $this->audit->record(
            'department_head_changed',
            $actor,
            'department',
            $department->id,
            $before,
            $this->headsOf($department),
            $head !== null && $head->wasChanged('department_id') ? ['placed_user_id' => $head->id, 'moved_from_department_id' => $movedFrom] : [],
        );

        return $department;
    }

    /**
     * Makes $head the department's second head, placing them in it (from another department if need be); null leaves
     * it with one head. It changes the organization chart only: whose scorecards they see and what they approve still
     * follows from who reports to them.
     *
     * @throws TeamActionDenied
     */
    public function setSecondHead(Department $department, ?User $head, User $actor): Department
    {
        $this->assertActive($department, 'choosing its second head');

        if ($department->second_head_user_id === $head?->id) {
            return $department;
        }

        if ($head !== null) {
            if ($department->head_user_id === null) {
                throw new TeamActionDenied("Choose the head of {$department->name} before a second one.");
            }

            if ($department->head_user_id === $head->id) {
                throw new TeamActionDenied("{$head->name} already heads {$department->name}. Choose someone else as the second head.");
            }

            $this->assertPlaceable($head);
            $this->assertNotHeadingAnother($head, $department);
        }

        $before = $this->headsOf($department);
        $movedFrom = $head !== null && $head->department_id !== $department->id ? $head->department_id : null;

        DB::transaction(function () use ($department, $head): void {
            $department->forceFill(['second_head_user_id' => $head?->id])->save();

            if ($head !== null && $head->department_id !== $department->id) {
                $head->forceFill(['department_id' => $department->id])->save();
                $this->dropSharedPlaces($department, [$head->id]);
            }
        });

        $this->audit->record(
            'department_head_changed',
            $actor,
            'department',
            $department->id,
            $before,
            $this->headsOf($department),
            $head !== null && $head->wasChanged('department_id') ? ['placed_user_id' => $head->id, 'moved_from_department_id' => $movedFrom] : [],
        );

        return $department;
    }

    /**
     * Makes these people the department's members: anyone listed from another department moves here, and an active
     * member left off the list no longer belongs to a department. The head stays a member.
     *
     * @param  list<int|string>  $userIds
     * @return array{added: list<int>, removed: list<int>, moved: array<int, int>}
     *
     * @throws TeamActionDenied
     */
    public function setMembers(Department $department, array $userIds, User $actor): array
    {
        $this->assertActive($department, 'changing its members');

        $ids = array_values(array_unique(array_map('intval', array_filter($userIds, fn ($id): bool => is_scalar($id) && (int) $id > 0))));
        $people = $ids === [] ? collect() : User::query()->whereIn('id', $ids)->get()->keyBy('id');

        if ($people->count() !== count($ids)) {
            throw new TeamActionDenied('Someone on the list is no longer on the team. Reload the page and try again.');
        }

        foreach ($people as $person) {
            $this->assertPlaceable($person);
            $this->assertNotHeadingAnother($person, $department);
        }

        foreach (array_filter($this->headsOf($department)) as $headId) {
            if (! $people->has($headId)) {
                $head = User::query()->find($headId);

                throw new TeamActionDenied(($head?->name ?? 'The head').' heads '.$department->name.', so they stay in it. Choose another head first.');
            }
        }

        $current = $this->activeMembers($department)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $added = array_values(array_diff($ids, $current));
        $removed = array_values(array_diff($current, $ids));
        $moved = [];

        foreach ($added as $id) {
            $from = $people->get($id)?->department_id;
            if ($from !== null) {
                $moved[$id] = (int) $from;
            }
        }

        if ($added === [] && $removed === []) {
            return ['added' => [], 'removed' => [], 'moved' => []];
        }

        DB::transaction(function () use ($department, $added, $removed): void {
            if ($added !== []) {
                User::query()->whereIn('id', $added)->update(['department_id' => $department->id]);
                $this->dropSharedPlaces($department, $added);
            }

            if ($removed !== []) {
                User::query()->whereIn('id', $removed)->where('department_id', $department->id)->update(['department_id' => null]);
            }
        });

        $this->audit->record(
            'department_members_changed',
            $actor,
            'department',
            $department->id,
            ['member_ids' => $current],
            ['member_ids' => $this->activeMembers($department)->pluck('id')->map(fn ($id): int => (int) $id)->all()],
            ['added' => $added, 'removed' => $removed, 'moved_from' => $moved],
        );

        return ['added' => $added, 'removed' => $removed, 'moved' => $moved];
    }

    /**
     * Moves one person into a department, or out of every department with null.
     *
     * @throws TeamActionDenied
     */
    public function move(User $person, ?Department $department, User $actor): void
    {
        if ($department !== null) {
            $this->assertActive($department, 'placing people in it');
            $this->assertPlaceable($person);
            $this->assertNotHeadingAnother($person, $department);
        } elseif ($this->headedBy($person) instanceof Department) {
            $headed = $this->headedBy($person);

            throw new TeamActionDenied("{$person->name} heads {$headed->name}, so they stay in it. Choose another head first.");
        }

        $from = $person->department_id;

        if ($from === $department?->id) {
            return;
        }

        DB::transaction(function () use ($person, $department): void {
            $person->forceFill(['department_id' => $department?->id])->save();

            if ($department !== null) {
                $this->dropSharedPlaces($department, [$person->id]);
            }
        });

        $this->audit->record(
            'department_members_changed',
            $actor,
            'user',
            $person->id,
            ['department_id' => $from],
            ['department_id' => $department?->id],
        );
    }

    /**
     * Makes these people the department's shared members: people whose main department is another one and who also
     * work here (a double role). Anyone left off the list is no longer shared here; their main department is untouched.
     *
     * @param  list<int|string>  $userIds
     * @return array{added: list<int>, removed: list<int>}
     *
     * @throws TeamActionDenied
     */
    public function setSharedMembers(Department $department, array $userIds, User $actor): array
    {
        $this->assertActive($department, 'changing who also works in it');

        $ids = array_values(array_unique(array_map('intval', array_filter($userIds, fn ($id): bool => is_scalar($id) && (int) $id > 0))));
        $people = $ids === [] ? collect() : User::query()->whereIn('id', $ids)->get()->keyBy('id');

        if ($people->count() !== count($ids)) {
            throw new TeamActionDenied('Someone on the list is no longer on the team. Reload the page and try again.');
        }

        foreach ($people as $person) {
            $this->assertPlaceable($person);

            if ($person->department_id === null) {
                throw new TeamActionDenied("{$person->name} is in no department yet. Place them in their main department first, then share them here.");
            }

            if ((int) $person->department_id === $department->id) {
                throw new TeamActionDenied("{$person->name} already belongs to {$department->name}, so they cannot also be shared into it.");
            }
        }

        $current = $this->activeSharedMembers($department)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $added = array_values(array_diff($ids, $current));
        $removed = array_values(array_diff($current, $ids));

        if ($added === [] && $removed === []) {
            return ['added' => [], 'removed' => []];
        }

        DB::transaction(function () use ($department, $added, $removed): void {
            if ($removed !== []) {
                $department->sharedMembers()->detach($removed);
            }

            if ($added !== []) {
                $department->sharedMembers()->attach($added);
            }
        });

        $this->audit->record(
            'department_shared_members_changed',
            $actor,
            'department',
            $department->id,
            ['shared_member_ids' => $current],
            ['shared_member_ids' => $this->activeSharedMembers($department)->pluck('id')->map(fn ($id): int => (int) $id)->all()],
            ['added' => $added, 'removed' => $removed],
        );

        return ['added' => $added, 'removed' => $removed];
    }

    /**
     * Archives a department: its members no longer belong to a department, nobody is shared into it and it has no head.
     * Its name is kept.
     *
     * @throws TeamActionDenied
     */
    public function archive(Department $department, User $actor): Department
    {
        if ($department->isArchived()) {
            throw new TeamActionDenied("{$department->name} is already archived.");
        }

        $before = [
            ...$this->snapshotOf($department),
            'member_ids' => $department->members()->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            'shared_member_ids' => $department->sharedMembers()->pluck('users.id')->map(fn ($id): int => (int) $id)->all(),
        ];

        DB::transaction(function () use ($department): void {
            User::query()->where('department_id', $department->id)->update(['department_id' => null]);
            $department->sharedMembers()->detach();
            $department->forceFill(['archived_at' => now(), 'head_user_id' => null, 'second_head_user_id' => null])->save();
        });

        $this->audit->record('department_archived', $actor, 'department', $department->id, $before, [...$this->snapshotOf($department), 'member_ids' => []]);

        return $department;
    }

    /**
     * Brings an archived department back, empty, at the end of the list.
     *
     * @throws TeamActionDenied
     */
    public function restore(Department $department, User $actor): Department
    {
        if (! $department->isArchived()) {
            throw new TeamActionDenied("{$department->name} is not archived.");
        }

        $before = $this->snapshotOf($department);
        $department->forceFill(['archived_at' => null, 'sort_order' => $this->nextSortOrder()])->save();

        $this->audit->record('department_restored', $actor, 'department', $department->id, $before, $this->snapshotOf($department));

        return $department;
    }

    /**
     * Puts the departments in this order. The list must name every department that is not archived, once each.
     *
     * @param  list<int|string>  $departmentIds
     *
     * @throws TeamActionDenied
     */
    public function reorder(array $departmentIds, User $actor): void
    {
        $ids = array_values(array_map('intval', array_filter($departmentIds, 'is_scalar')));
        $active = Department::query()->active()->ordered()->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if (count($ids) !== count(array_unique($ids)) || array_diff($ids, $active) !== [] || array_diff($active, $ids) !== []) {
            throw new TeamActionDenied('The departments have changed since the page loaded. Reload the page and try again.');
        }

        if ($ids === $active) {
            return;
        }

        DB::transaction(function () use ($ids): void {
            foreach ($ids as $position => $id) {
                Department::query()->whereKey($id)->update(['sort_order' => $position + 1]);
            }
        });

        $this->audit->record('department_updated', $actor, 'department', null, ['order' => $active], ['order' => $ids]);
    }

    /** The department this person heads, alone or as one of two heads, when it is not archived. */
    public function headedBy(User $person): ?Department
    {
        return Department::query()->active()
            ->where(fn (Builder $query) => $query->where('head_user_id', $person->id)->orWhere('second_head_user_id', $person->id))
            ->first();
    }

    /**
     * Active staff in a department, by name.
     *
     * @return Collection<int, User>
     */
    public function activeMembers(Department $department): Collection
    {
        return self::staff($department->members()->getQuery())->orderBy('name')->get();
    }

    /**
     * Active staff from other departments who also work in this one, by name.
     *
     * @return Collection<int, User>
     */
    public function activeSharedMembers(Department $department): Collection
    {
        return self::staff($department->sharedMembers()->getQuery())->orderBy('users.name')->get(['users.*']);
    }

    /**
     * Limits a query on users to active staff who can belong to a department: never a machine account.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public static function staff(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where(fn ($people) => $people->whereNull('role')->orWhere('role', '!=', Role::MachineService->value));
    }

    /**
     * @throws TeamActionDenied
     */
    private function validName(string $name, ?int $exceptId): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        $length = mb_strlen($name);

        if ($length < self::NAME_MIN) {
            throw new TeamActionDenied('Give the department a name of at least '.self::NAME_MIN.' characters.');
        }

        if ($length > self::NAME_MAX) {
            throw new TeamActionDenied('Keep the department name to '.self::NAME_MAX.' characters or fewer.');
        }

        $taken = Department::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->first();

        if ($taken instanceof Department) {
            throw new TeamActionDenied($taken->isArchived()
                ? "An archived department is already called \"{$taken->name}\". Restore it instead."
                : "A department is already called \"{$taken->name}\".");
        }

        return $name;
    }

    /**
     * @throws TeamActionDenied
     */
    private function assertActive(Department $department, string $doing): void
    {
        if ($department->isArchived()) {
            throw new TeamActionDenied("{$department->name} is archived. Restore it before {$doing}.");
        }
    }

    /**
     * @throws TeamActionDenied
     */
    private function assertPlaceable(User $person): void
    {
        if ($person->role?->isMachine() ?? false) {
            throw new TeamActionDenied("{$person->name} is a system account, so they cannot belong to a department.");
        }

        if (! $person->is_active) {
            throw new TeamActionDenied("{$person->name} is disabled, so they cannot belong to a department.");
        }
    }

    /**
     * @throws TeamActionDenied
     */
    private function assertNotHeadingAnother(User $person, Department $department): void
    {
        $headed = $this->headedBy($person);

        if ($headed instanceof Department && $headed->id !== $department->id) {
            throw new TeamActionDenied("{$person->name} heads {$headed->name}. Choose another head for {$headed->name} first.");
        }
    }

    /**
     * Someone who becomes a main member of a department is no longer shared into it.
     *
     * @param  list<int>  $userIds
     */
    private function dropSharedPlaces(Department $department, array $userIds): void
    {
        DB::table('department_shared_members')->where('department_id', $department->id)->whereIn('user_id', $userIds)->delete();
    }

    private function nextSortOrder(): int
    {
        return min(65535, (int) Department::query()->max('sort_order') + 1);
    }

    /** @return array{head_user_id: int|null, second_head_user_id: int|null} */
    private function headsOf(Department $department): array
    {
        return ['head_user_id' => $department->head_user_id, 'second_head_user_id' => $department->second_head_user_id];
    }

    /**
     * What the audit log keeps of a department.
     *
     * @return array{name: string, head_user_id: int|null, second_head_user_id: int|null, sort_order: int, archived_at: string|null}
     */
    private function snapshotOf(Department $department): array
    {
        return [
            'name' => $department->name,
            ...$this->headsOf($department),
            'sort_order' => (int) $department->sort_order,
            'archived_at' => $department->archived_at?->toIso8601String(),
        ];
    }
}
