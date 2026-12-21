<?php

namespace App\Hr\Office;

use App\Hr\Access\HrScopes;
use App\Hr\HrAccess;
use App\Models\HrCompany;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Who may open which site on the Live office page. A site is one company or branch of the group, and
 * only that unit: a company's plan does not take in its branches.
 *
 * - The floor plan of a site is read by HR and by viewers (a country or general manager) whose scope covers it, by an
 *   administrator, and by everyone placed in that unit, for their own unit only.
 * - It is changed only by HR who look after the site, or an administrator. A viewer never changes it.
 * - Today on a site (who is in, late, away) is read only by HR and viewers whose scope covers it and administrators:
 *   people do not get their colleagues' arrival times.
 */
final class OfficeSites
{
    public function __construct(
        private readonly HrAccess $access,
        private readonly HrScopes $scopes,
    ) {}

    public function canRead(User $user, HrCompany $site): bool
    {
        return $this->canSeeToday($user, $site) || $this->ownUnit($user) === $site->id;
    }

    public function canEdit(User $user, HrCompany $site): bool
    {
        return $user->is_active && $this->access->managesCompany($user, $site);
    }

    public function canSeeToday(User $user, HrCompany $site): bool
    {
        return $user->is_active && $this->access->visible($user)->coversCompany($site->id);
    }

    /**
     * The sites this person may open, by name: those their HR or viewer scope covers and their own unit. Closed
     * companies are left out unless it is their own.
     *
     * @return Collection<int, HrCompany>
     */
    public function sitesFor(User $user): Collection
    {
        $own = $this->ownUnit($user);
        $ids = $this->scopes->companiesFor($user, managedOnly: false)->pluck('id')->all();

        if ($own !== null) {
            $ids[] = $own;
        }

        if ($ids === []) {
            return collect();
        }

        return HrCompany::query()->whereIn('id', array_values(array_unique($ids)))
            ->where(fn ($companies) => $companies->where('is_active', true)->when($own !== null, fn ($active) => $active->orWhere('id', $own)))
            ->orderBy('name')
            ->get();
    }

    /**
     * The site to show: the one asked for when this person may open it, else their own unit, else the first they may
     * open. Null when there is none. A site asked for that they may not open is refused, not swapped for another.
     *
     * @param  Collection<int, HrCompany>  $sites  sitesFor() of the same person.
     * @return array{site: HrCompany|null, refused: bool}
     */
    public function choose(User $user, Collection $sites, mixed $requested): array
    {
        if (is_numeric($requested) && (int) $requested > 0) {
            $site = $sites->firstWhere('id', (int) $requested);

            return ['site' => $site, 'refused' => $site === null];
        }

        $own = $this->ownUnit($user);

        return ['site' => ($own === null ? null : $sites->firstWhere('id', $own)) ?? $sites->first(), 'refused' => false];
    }

    /** The company or branch on the person's own employee file. */
    public function ownUnit(User $user): ?int
    {
        $user->loadMissing('employeeProfile');

        return $user->employeeProfile?->company_id;
    }
}
