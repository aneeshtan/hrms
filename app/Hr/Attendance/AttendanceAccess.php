<?php

namespace App\Hr\Attendance;

use App\Hr\Access\Scope;
use App\Hr\HrAccess;
use App\Models\User;
use App\Team\Departments;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who sees whose attendance. Everyone sees their own; a reporting manager sees their direct reports; HR see the
 * people they look after (everyone on staff for HR of the whole group); a country or general manager with a viewer
 * grant reads the people it covers. A manager or the person's HR decides explanations and overtime, never their own;
 * a viewer decides nothing.
 */
final class AttendanceAccess
{
    /** @var array<int, bool> */
    private array $withTeam = [];

    public function __construct(private readonly HrAccess $access) {}

    /** Does HR work for at least some people: uploads, scanner links and office hours open up. */
    public function managesHr(User $user): bool
    {
        return $this->access->manages($user);
    }

    /** Does HR for the whole group: the settings that apply to everyone open up. */
    public function managesGroup(User $user): bool
    {
        return $this->access->managesGroup($user);
    }

    /** Reads others through HR work or a viewer grant, rather than only as a reporting manager. */
    public function readsScope(User $user): bool
    {
        return ! $this->access->visible($user)->isEmpty();
    }

    /** The people this person does HR for. */
    public function managed(User $user): Scope
    {
        return $this->access->managed($user);
    }

    public function hasTeam(User $user): bool
    {
        return $this->withTeam[$user->id] ??= User::query()->where('reports_to_id', $user->id)->where('is_active', true)->exists();
    }

    /** Whether the viewer sees a team or company board at all. */
    public function seesOthers(User $viewer): bool
    {
        return $this->readsScope($viewer) || $this->hasTeam($viewer);
    }

    public function canSee(User $viewer, User $person): bool
    {
        return $viewer->id === $person->id || $person->reports_to_id === $viewer->id || $this->access->sees($viewer, $person);
    }

    /** The person's manager or their HR; never the person themselves, never a viewer. */
    public function canDecide(User $viewer, User $person): bool
    {
        return $viewer->id !== $person->id && ($person->reports_to_id === $viewer->id || $this->access->managesPerson($viewer, $person));
    }

    /**
     * Everyone on the viewer's board, with the file, company, grade and department loaded. Walks the whole scope: use
     * scope() with paging for a page.
     *
     * @return Collection<int, User>
     */
    public function people(User $viewer): Collection
    {
        return $this->scope($viewer, Departments::staff(User::query()))
            ->with(['employeeProfile.company:id,name', 'employeeProfile.grade:id,code', 'department:id,name'])
            ->orderBy('name')
            ->get();
    }

    /**
     * Narrows a query of users to the viewer's board: the people their HR work or viewer grant covers, and their
     * direct reports.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scope(User $viewer, Builder $query): Builder
    {
        $scope = $this->access->visible($viewer);

        if ($scope->isAll()) {
            return $query;
        }

        if ($scope->isEmpty()) {
            return $query->where('reports_to_id', $viewer->id);
        }

        return $query->where(fn ($people) => $people
            ->where(fn ($inScope) => $scope->constrainUsers($inScope))
            ->orWhere('reports_to_id', $viewer->id));
    }

    /**
     * Narrows records that belong to a person (explanations, attendance days) to those the viewer decides: their
     * direct reports' and those of the people they do HR for.
     *
     * @template TBuilder of QueryBuilder
     *
     * @param  TBuilder  $records
     * @return TBuilder
     */
    public function constrainDecidable(User $viewer, QueryBuilder $records, string $userColumn = 'user_id'): QueryBuilder
    {
        $scope = $this->access->managed($viewer);

        if ($scope->isAll()) {
            return $records;
        }

        $reports = User::query()->where('reports_to_id', $viewer->id)->select('id');

        return $records->where(fn ($mine) => $mine
            ->whereIn($userColumn, $reports)
            ->when(! $scope->isEmpty(), fn ($or) => $or->orWhere(fn ($hr) => $scope->constrainByUser($hr, $userColumn))));
    }
}
