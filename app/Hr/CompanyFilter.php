<?php

namespace App\Hr;

use App\Hr\Access\HrScopes;
use App\Models\HrCompany;
use App\Models\User;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * The company filter of the pages that list staff (attendance, the team calendar). It offers the companies and
 * branches in the viewer's scope, and with more than one to offer it starts on one company rather than everyone, so a
 * page for a large group opens on a single company. "All" shows everyone in the viewer's scope. Choosing a company
 * takes in its branches. The filter only ever narrows: the viewer's scope is applied separately.
 */
final class CompanyFilter
{
    /** The value of the filter that shows everyone in the viewer's scope. */
    public const ALL = 'all';

    public function __construct(private readonly HrScopes $scopes) {}

    /**
     * The companies on offer and the one chosen: what was asked for, else the first company in the viewer's scope
     * when there is more than one to choose from, else everyone (null).
     *
     * @param  bool  $managedOnly  Offer the companies the viewer does HR for; false for a viewer reading a scope.
     * @return array{options: Collection<int, HrCompany>, selected: int|null}
     */
    public function resolve(User $viewer, mixed $requested, bool $managedOnly = true): array
    {
        $options = $this->scopes->companiesFor($viewer, $managedOnly);

        if ($requested === self::ALL) {
            return ['options' => $options, 'selected' => null];
        }

        if (is_numeric($requested) && (int) $requested > 0) {
            return ['options' => $options, 'selected' => (int) $requested];
        }

        if ($options->count() <= 1) {
            return ['options' => $options, 'selected' => null];
        }

        $top = $options->first(fn (HrCompany $company): bool => $company->parent_id === null || ! $options->contains('id', $company->parent_id));

        return ['options' => $options, 'selected' => ($top ?? $options->first())->id];
    }

    /**
     * Narrows a query of users to the people placed in a company or any branch under it.
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $users
     * @return TBuilder
     */
    public function constrain(Builder $users, ?int $companyId, string $idColumn = 'users.id'): Builder
    {
        if ($companyId === null) {
            return $users;
        }

        return $users->whereIn($idColumn, fn ($profiles) => $profiles
            ->select('user_id')
            ->from('employee_profiles')
            ->whereIn('company_id', $this->withBranches($companyId)));
    }

    /** @return list<int> */
    private function withBranches(int $companyId): array
    {
        $ids = [$companyId];
        $parents = [$companyId];

        while ($parents !== []) {
            $children = HrCompany::query()->whereIn('parent_id', $parents)->whereNotIn('id', $ids)->pluck('id')->all();
            $ids = array_merge($ids, $children);
            $parents = $children;
        }

        return $ids;
    }
}
