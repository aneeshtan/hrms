<?php

namespace App\Hr\Payroll;

use App\Hr\Access\HrScopes;
use App\Hr\Access\Scope;
use App\Models\HrCompany;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;

/**
 * Who may work with money in HR: payroll runs, provisions, the Finance hand-off, bonus and review amounts. It takes
 * both doing HR for the people (the managed scope) and a grant that opens their pay (the pay scope). HR for the whole
 * group with no grants holds both for everyone, exactly as before scopes; HR over a company without pay runs the
 * people processes but is refused these pages.
 */
final class PayAccess
{
    public function __construct(private readonly HrScopes $scopes) {}

    /** The people (and companies) whose pay this person both manages and may see. */
    public function scope(User $actor): Scope
    {
        $managed = $this->scopes->managed($actor);
        $pay = $this->scopes->pay($actor);

        if ($managed->isAll() && $pay->isAll()) {
            return Scope::everyone();
        }

        if ($managed->isAll()) {
            return $pay;
        }

        if ($pay->isAll()) {
            return $managed;
        }

        return new Scope(false, array_values(array_intersect($managed->companyIds, $pay->companyIds)));
    }

    /** Whether the person works with the pay of a company or branch. A record with no company is the whole group's. */
    public function coversCompany(User $actor, HrCompany|int|null $company): bool
    {
        return $this->scope($actor)->coversCompany($company instanceof HrCompany ? $company->id : $company);
    }

    /** Whether the person works with this person's pay: does HR for them and may see their pay. */
    public function coversPerson(User $actor, User $person): bool
    {
        return $this->scope($actor)->covers($person);
    }

    /** Whether the person works with pay for anyone at all. */
    public function any(User $actor): bool
    {
        return ! $this->scope($actor)->isEmpty();
    }

    /**
     * Refuses a company, or a record carrying one, unless the person does HR for it and sees its pay.
     *
     * @throws AuthorizationException
     */
    public function authorizeCompany(User $actor, HrCompany|int|null $company): void
    {
        $id = $company instanceof HrCompany ? $company->id : $company;

        if (! $this->scopes->managed($actor)->coversCompany($id)) {
            throw new AuthorizationException($id === null ? 'Only HR for the whole group works with this.' : 'That company is outside the people you look after.');
        }

        if (! $this->scopes->pay($actor)->coversCompany($id)) {
            throw new AuthorizationException('This shows pay, and your HR access does not include pay. HR for the whole group, or someone whose access includes pay, does this.');
        }
    }

    /**
     * Refuses every company of a list unless all of them are covered.
     *
     * @param  iterable<int|null>  $companyIds
     *
     * @throws AuthorizationException
     */
    public function authorizeCompanies(User $actor, iterable $companyIds): void
    {
        foreach ($companyIds as $id) {
            $this->authorizeCompany($actor, $id);
        }
    }

    /**
     * Refuses a person's pay unless the actor does HR for them and sees their pay.
     *
     * @throws AuthorizationException
     */
    public function authorizePerson(User $actor, User $person): void
    {
        if (! $this->scopes->managed($actor)->covers($person)) {
            throw new AuthorizationException($person->name.' is outside the people you look after.');
        }

        if (! $this->scopes->pay($actor)->covers($person)) {
            throw new AuthorizationException('This shows the pay of '.$person->name.', and your HR access does not include pay.');
        }
    }

    /**
     * Whether the person does HR for a whole country: every company and branch in it. Settings kept by country (a
     * minimum wage, a benefit for one country) change only with that. With no country, only HR for the whole group.
     */
    public function managesCountry(User $actor, ?string $country): bool
    {
        $scope = $this->scopes->managed($actor);

        if ($scope->isAll()) {
            return true;
        }

        if ($country === null || $country === '') {
            return false;
        }

        $ids = HrCompany::query()->where('country', strtoupper($country))->pluck('id');

        return $ids->isNotEmpty() && $ids->every(fn ($id): bool => $scope->coversCompany((int) $id));
    }

    /** @throws AuthorizationException */
    public function authorizeCountry(User $actor, ?string $country): void
    {
        if (! $this->managesCountry($actor, $country)) {
            throw new AuthorizationException($country === null || $country === '' ? 'Only HR for the whole group can change this.' : 'Only HR for the whole of '.strtoupper($country).', or for the whole group, can change this.');
        }
    }

    /**
     * Refuses unless the person works with pay for somebody: the door to the payroll and pay pages.
     *
     * @throws AuthorizationException
     */
    public function authorizeAny(User $actor): void
    {
        if (! $this->any($actor)) {
            throw new AuthorizationException('These pages show pay, and your HR access does not include pay. HR for the whole group, or someone whose access includes pay, works here.');
        }
    }

    /**
     * The companies and branches whose pay the person works with, by name: the choices of a payroll company picker.
     *
     * @return Collection<int, HrCompany>
     */
    public function companies(User $actor): Collection
    {
        $scope = $this->scope($actor);

        return $this->scopes->companiesFor($actor)->filter(fn (HrCompany $company): bool => $scope->coversCompany($company->id))->values();
    }

    /**
     * Refuses a run that is for one company with its branches, or for the whole group when it has no company (a
     * compensation review or a bonus run), unless the person works with the pay of all of it.
     *
     * @throws AuthorizationException
     */
    public function authorizeRunFor(User $actor, ?int $companyId): void
    {
        $companyId === null ? $this->authorizeCompany($actor, null) : $this->authorizeCompanies($actor, self::withBranches($companyId));
    }

    /** Whether the person works with the pay of all of a run that is for a company with its branches, or the group. */
    public function coversRunFor(User $actor, ?int $companyId): bool
    {
        foreach ($companyId === null ? [null] : self::withBranches($companyId) as $id) {
            if (! $this->coversCompany($actor, $id)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A company with every branch under it, however deep.
     *
     * @return list<int>
     */
    public static function withBranches(int $companyId): array
    {
        $parents = HrCompany::query()->pluck('parent_id', 'id');
        $ids = [];
        $queue = [$companyId];

        while ($queue !== []) {
            $id = array_shift($queue);

            if (in_array($id, $ids, true) || ! $parents->has($id)) {
                continue;
            }

            $ids[] = $id;
            array_push($queue, ...$parents->filter(fn ($parent): bool => (int) $parent === $id)->keys()->map(fn ($key): int => (int) $key)->all());
        }

        return $ids;
    }
}
