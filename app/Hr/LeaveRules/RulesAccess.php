<?php

namespace App\Hr\LeaveRules;

use App\Hr\HrAccess;
use App\Models\HrCompany;
use App\Models\HrHoliday;
use App\Models\HrLeaveType;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;

/**
 * Who changes which leave rules. A rule for everyone (a kind of leave with no country or company, and the general
 * leave settings) is changed only by HR for the whole group. A rule for a country, and that country's public holidays,
 * by HR who look after every company and branch of the country. A rule for one company, by HR who look after the
 * company and every branch under it. Scoped HR read the rules for everyone and those of the countries and companies
 * they work in, but change only their own.
 */
final class RulesAccess
{
    /** @var Collection<int, HrCompany>|null */
    private ?Collection $companies = null;

    public function __construct(private readonly HrAccess $access) {}

    /** Looks after every company and branch of the country (and the country has at least one), or the whole group. */
    public function managesCountry(User $actor, ?string $country): bool
    {
        if ($this->access->managesGroup($actor)) {
            return true;
        }

        $ofCountry = $this->companies()->where('country', strtoupper((string) $country));

        return $country !== null && $ofCountry->isNotEmpty()
            && $ofCountry->every(fn (HrCompany $company): bool => $this->access->managesCompany($actor, $company->id));
    }

    /** Looks after the company and every branch under it, however deep, or the whole group. */
    public function managesWholeCompany(User $actor, ?int $companyId): bool
    {
        if ($this->access->managesGroup($actor)) {
            return true;
        }

        if ($companyId === null || ! $this->companies()->has($companyId)) {
            return false;
        }

        foreach ($this->withBranches($companyId) as $id) {
            if (! $this->access->managesCompany($actor, $id)) {
                return false;
            }
        }

        return true;
    }

    /** May add or change a kind of leave that applies to this country or company, or to everyone when both are empty. */
    public function canChangeRule(User $actor, ?string $country, ?int $companyId): bool
    {
        if ($companyId !== null) {
            return $this->managesWholeCompany($actor, $companyId);
        }

        return $country === null || $country === '' ? $this->access->managesGroup($actor) : $this->managesCountry($actor, $country);
    }

    public function canChangeType(User $actor, HrLeaveType $type): bool
    {
        return $this->canChangeRule($actor, $type->country, $type->company_id);
    }

    /** @throws AuthorizationException */
    public function authorizeRule(User $actor, ?string $country, ?int $companyId): void
    {
        if ($this->canChangeRule($actor, $country, $companyId)) {
            return;
        }

        throw new AuthorizationException($companyId !== null
            ? 'Only HR who look after that company and all its branches can change its leave rules.'
            : ($country === null || $country === '' ? 'Only HR for the whole group can change the leave rules for everyone.' : 'Only HR who look after all of '.strtoupper($country).' can change its leave rules and holidays.'));
    }

    /** @throws AuthorizationException */
    public function authorizeCountry(User $actor, string $country): void
    {
        $this->authorizeRule($actor, $country, null);
    }

    /**
     * The countries the actor works in: those of every company and branch in their HR or viewer scope. Everything for
     * HR of the whole group.
     *
     * @return list<string>
     */
    public function countriesSeen(User $actor): array
    {
        $scope = $this->access->visible($actor);

        return $this->companies()
            ->filter(fn (HrCompany $company): bool => $scope->coversCompany($company->id))
            ->pluck('country')->filter()->map(fn (string $country): string => strtoupper($country))->unique()->sort()->values()->all();
    }

    /**
     * The kinds of leave HR entered that the actor may read: those for everyone, and those of the countries and
     * companies they work in.
     *
     * @param  Collection<int, HrLeaveType>  $types
     * @return Collection<int, HrLeaveType>
     */
    public function typesSeen(User $actor, Collection $types): Collection
    {
        $scope = $this->access->visible($actor);

        if ($scope->isAll()) {
            return $types;
        }

        $countries = $this->countriesSeen($actor);

        return $types->filter(fn (HrLeaveType $type): bool => $type->company_id !== null
            ? $scope->coversCompany($type->company_id)
            : ($type->country === null || in_array(strtoupper($type->country), $countries, true)))->values();
    }

    /**
     * The holidays the actor may read, by country and year: those of the countries they work in.
     *
     * @param  Collection<string, Collection<int, Collection<int, HrHoliday>>>  $listing
     * @return Collection<string, Collection<int, Collection<int, HrHoliday>>>
     */
    public function holidaysSeen(User $actor, Collection $listing): Collection
    {
        if ($this->access->visible($actor)->isAll()) {
            return $listing;
        }

        $countries = $this->countriesSeen($actor);

        return $listing->filter(fn (Collection $years, string $country): bool => in_array(strtoupper($country), $countries, true));
    }

    /** @return list<int> */
    private function withBranches(int $companyId): array
    {
        $ids = [];
        $queue = [$companyId];

        while ($queue !== []) {
            $id = array_shift($queue);

            if (in_array($id, $ids, true)) {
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
        return $this->companies ??= HrCompany::query()->get(['id', 'parent_id', 'country'])->keyBy('id');
    }
}
