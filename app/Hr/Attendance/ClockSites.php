<?php

namespace App\Hr\Attendance;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Org\Organisation;
use App\Models\EmployeeProfile;
use App\Models\HrClockSite;
use App\Models\HrCompany;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Where clock-in from the phone is on, and its boundary: per company or branch, a point on the map and a radius in
 * metres. A branch without its own line follows its company's. HR of the company turns it on and sets the boundary;
 * "anywhere" lifts the boundary for the whole company, and HR can lift it for one person (field staff) on their own.
 * Nothing is on until HR turns it on.
 */
final class ClockSites
{
    public const MIN_RADIUS = 20;

    public const MAX_RADIUS = 5000;

    /** @var Collection<int, HrClockSite>|null */
    private ?Collection $sites = null;

    public function __construct(
        private readonly Organisation $organisation,
        private readonly HrAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    public function forget(): void
    {
        $this->sites = null;
    }

    /** @return Collection<int, HrClockSite> By company id. */
    public function all(): Collection
    {
        return $this->sites ??= HrClockSite::query()->get()->keyBy('company_id');
    }

    /** The site of a company: its own line, else its parent company's. */
    public function siteOf(?int $companyId): ?HrClockSite
    {
        if ($companyId === null) {
            return null;
        }

        $own = $this->all()->get($companyId);

        if ($own !== null) {
            return $own;
        }

        $parentId = $this->organisation->companies()->get($companyId)?->parent_id;

        return $parentId === null ? null : $this->all()->get($parentId);
    }

    /** The site a person clocks in at, by the company on their file. */
    public function siteFor(User $person): ?HrClockSite
    {
        return $this->siteOf($person->employeeProfile?->company_id);
    }

    /** Whether the person may clock in from their phone. */
    public function enabledFor(User $person): bool
    {
        return (bool) $this->siteFor($person)?->enabled;
    }

    /** Whether the boundary is lifted for the person: for their whole company, or for them. */
    public function anywhereFor(User $person): bool
    {
        return (bool) $this->siteFor($person)?->anywhere || (bool) $person->employeeProfile?->clock_anywhere;
    }

    /**
     * HR of the company turns clock-in on or off and sets the boundary.
     *
     * @param  array{enabled?: bool, latitude?: float|string|null, longitude?: float|string|null, radius_m?: int|string|null, anywhere?: bool}  $input
     */
    public function save(HrCompany $company, array $input, User $actor): HrClockSite
    {
        $this->access->authorizeCompany($actor, $company);
        $latitude = $input['latitude'] ?? null;
        $longitude = $input['longitude'] ?? null;
        $enabled = (bool) ($input['enabled'] ?? false);
        $anywhere = (bool) ($input['anywhere'] ?? false);
        $radius = (int) ($input['radius_m'] ?? 150);

        if (($latitude === null || $latitude === '') !== ($longitude === null || $longitude === '')) {
            throw new LeaveDenied('Give both the latitude and the longitude of the site, or neither.');
        }

        if ($enabled && ! $anywhere && ($latitude === null || $latitude === '')) {
            throw new LeaveDenied('Set where the site is (latitude and longitude) before turning clock-in on, or allow it from anywhere.');
        }

        if ($radius < self::MIN_RADIUS || $radius > self::MAX_RADIUS) {
            throw new LeaveDenied('The radius is between '.self::MIN_RADIUS.' and '.self::MAX_RADIUS.' metres.');
        }

        $site = HrClockSite::query()->firstOrNew(['company_id' => $company->id]);
        $before = $site->exists ? $site->only(['enabled', 'latitude', 'longitude', 'radius_m', 'anywhere']) : null;
        $site->fill([
            'enabled' => $enabled,
            'latitude' => $latitude === null || $latitude === '' ? null : number_format((float) $latitude, 6, '.', ''),
            'longitude' => $longitude === null || $longitude === '' ? null : number_format((float) $longitude, 6, '.', ''),
            'radius_m' => $radius,
            'anywhere' => $anywhere,
        ])->save();
        $this->sites = null;
        $this->audit->record('hr_clock_site_saved', $actor, 'hr_company', $company->id, $before, $site->only(['enabled', 'latitude', 'longitude', 'radius_m', 'anywhere']));

        return $site;
    }

    /** HR lets one person clock in from anywhere (field staff), or takes it back. */
    public function setAnywhere(User $person, bool $anywhere, User $actor): void
    {
        $this->access->authorizePerson($actor, $person);
        $profile = EmployeeProfile::query()->firstOrNew(['user_id' => $person->id]);
        $before = (bool) $profile->clock_anywhere;

        if ($before === $anywhere) {
            return;
        }

        $profile->clock_anywhere = $anywhere;
        $profile->save();
        $this->audit->record('hr_clock_anywhere_set', $actor, 'user', $person->id, ['clock_anywhere' => $before], ['clock_anywhere' => $anywhere]);
    }

    /** The distance between two points on the earth, in metres. */
    public static function distance(float $fromLatitude, float $fromLongitude, float $toLatitude, float $toLongitude): float
    {
        $radius = 6371000.0;
        $dLat = deg2rad($toLatitude - $fromLatitude);
        $dLng = deg2rad($toLongitude - $fromLongitude);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($fromLatitude)) * cos(deg2rad($toLatitude)) * sin($dLng / 2) ** 2;

        return $radius * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /** "850 m" or "1.2 km". */
    public static function describeDistance(float $metres): string
    {
        return $metres < 1000 ? (int) round($metres).' m' : rtrim(rtrim(number_format($metres / 1000, 1), '0'), '.').' km';
    }
}
