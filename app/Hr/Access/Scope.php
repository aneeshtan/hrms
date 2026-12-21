<?php

namespace App\Hr\Access;

use App\Models\User;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * The part of the group one person reaches for HR: everyone, or the people of a set of companies and branches. A
 * person with no company on their file belongs to nobody's country or company, so only a whole-group scope covers
 * them. An empty scope covers no one.
 */
final readonly class Scope
{
    /**
     * @param  bool  $all  The whole group, people with no company included.
     * @param  list<int>  $companyIds  Companies and branches covered when not the whole group.
     */
    public function __construct(
        public bool $all,
        public array $companyIds = [],
    ) {}

    public static function everyone(): self
    {
        return new self(true);
    }

    public static function nobody(): self
    {
        return new self(false, []);
    }

    public function isAll(): bool
    {
        return $this->all;
    }

    public function isEmpty(): bool
    {
        return ! $this->all && $this->companyIds === [];
    }

    public function coversCompany(?int $companyId): bool
    {
        return $this->all || ($companyId !== null && in_array($companyId, $this->companyIds, true));
    }

    /** Whether the person's company is in the scope. Reads the person's employee file. */
    public function covers(User $person): bool
    {
        return $this->all || $this->coversCompany($person->employeeProfile?->company_id);
    }

    /**
     * Narrows a query of users to the people in the scope.
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $users
     * @return TBuilder
     */
    public function constrainUsers(Builder $users, string $idColumn = 'users.id'): Builder
    {
        return $this->constrainByUser($users, $idColumn);
    }

    /**
     * Narrows a query of records that belong to a person (leave, letters, claims) to the people in the scope.
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $records
     * @param  string  $userColumn  The column holding the person's user id.
     * @return TBuilder
     */
    public function constrainByUser(Builder $records, string $userColumn = 'user_id'): Builder
    {
        if ($this->all) {
            return $records;
        }

        if ($this->companyIds === []) {
            return $records->whereRaw('1 = 0');
        }

        return $records->whereIn($userColumn, fn ($profiles) => $profiles
            ->select('user_id')
            ->from('employee_profiles')
            ->whereIn('company_id', $this->companyIds));
    }

    /**
     * Narrows a query of records that carry their own company (payroll runs, budgets, requisitions) to the scope.
     * A record with no company belongs to the whole group.
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $records
     * @return TBuilder
     */
    public function constrainByCompany(Builder $records, string $companyColumn = 'company_id'): Builder
    {
        if ($this->all) {
            return $records;
        }

        return $this->companyIds === []
            ? $records->whereRaw('1 = 0')
            : $records->whereIn($companyColumn, $this->companyIds);
    }
}
