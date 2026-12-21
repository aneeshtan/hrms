<?php

namespace App\Hr\Travel;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Org\Organisation;
use App\Models\HrTravelBand;
use App\Models\HrTravelRate;
use App\Models\HrTravelRequest;
use App\Models\HrTravelZone;
use App\Models\User;
use App\Settings\SettingsStore;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The travel policy HR keeps on the Travel & expenses page: zones of countries, bands of grades, and for each zone and
 * band a per diem and a hotel cap per night in US dollars; the class each band flies by flight length; and a daily
 * secondment rate per zone. From these it works out what a trip is entitled to.
 */
final class TravelPolicy
{
    /** The currency the policy's figures are in. */
    public const CURRENCY = 'USD';

    /** Where a person works when their file names no company. */
    public const HOME_COUNTRY = 'AE';

    /** Working days of notice a trip needs until HR sets another number. */
    public const DEFAULT_LEAD_DAYS = 14;

    public const MAX_LEAD_DAYS = 90;

    private const LEAD_DAYS_SETTING = 'hr.travel.lead_working_days';

    /** @var Collection<int, HrTravelZone>|null */
    private ?Collection $zones = null;

    /** @var Collection<int, HrTravelBand>|null */
    private ?Collection $bands = null;

    /** @var Collection<string, HrTravelRate>|null */
    private ?Collection $rates = null;

    public function __construct(
        private readonly Organisation $organisation,
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly SettingsStore $settings,
    ) {}

    /** How many working days before departure a trip must be asked for; sooner needs an urgent reason. HR for the group sets it. */
    public function leadWorkingDays(): int
    {
        $days = $this->settings->get(self::LEAD_DAYS_SETTING);

        return is_numeric($days) ? max(0, min(self::MAX_LEAD_DAYS, (int) $days)) : self::DEFAULT_LEAD_DAYS;
    }

    public function saveLeadWorkingDays(int $days, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($actor);

        $days = max(0, min(self::MAX_LEAD_DAYS, $days));
        $before = $this->leadWorkingDays();

        if ($days !== $before) {
            $this->settings->set(self::LEAD_DAYS_SETTING, $days, $actor);
            $this->audit->record('hr_travel_lead_days_changed', $actor, 'hr_travel_policy', null, ['days' => $before], ['days' => $days]);
        }
    }

    /** @return Collection<int, HrTravelZone> */
    public function zones(): Collection
    {
        return $this->zones ??= HrTravelZone::query()->orderBy('sort_order')->orderBy('id')->get();
    }

    /** @return Collection<int, HrTravelBand> */
    public function bands(): Collection
    {
        return $this->bands ??= HrTravelBand::query()->orderBy('sort_order')->orderBy('id')->get();
    }

    public function rate(HrTravelZone $zone, HrTravelBand $band): ?HrTravelRate
    {
        $this->rates ??= HrTravelRate::query()->get()->keyBy(fn (HrTravelRate $rate): string => $rate->hr_travel_zone_id.':'.$rate->hr_travel_band_id);

        return $this->rates->get($zone->id.':'.$band->id);
    }

    /** The zone a country is in: the zone listing it, else the zone listing "*". */
    public function zoneFor(string $country): ?HrTravelZone
    {
        $country = strtoupper(trim($country));

        return $this->zones()->first(fn (HrTravelZone $zone): bool => in_array($country, $zone->countryCodes(), true))
            ?? $this->zones()->first(fn (HrTravelZone $zone): bool => in_array(HrTravelZone::ANY_OTHER, $zone->countryCodes(), true));
    }

    /** The band a person's grade falls in, if they have a grade and a band covers it. */
    public function bandFor(User $person): ?HrTravelBand
    {
        $code = $this->organisation->gradeOf($person)?->code;

        return $this->bands()->first(fn (HrTravelBand $band): bool => $band->covers($code));
    }

    /** The country a person works in: their company's, else the UAE. */
    public function homeCountry(User $person): string
    {
        return strtoupper($this->organisation->companyOf($person)?->country ?: self::HOME_COUNTRY);
    }

    /**
     * What a trip is entitled to under the policy. Amounts are in US dollars and null when the person has no grade
     * band or the destination no zone. Without a band the class allowed is economy.
     *
     * @return array{zone: HrTravelZone|null, band: HrTravelBand|null, days: int, nights: int, per_diem_rate: float|null, per_diem_total: float|null, hotel_cap: float|null, hotel_total: float|null, class: string, class_label: string, above: bool, missing: string|null}
     */
    public function entitlement(HrTravelRequest $trip): array
    {
        $zone = $this->zoneFor($trip->country);
        $band = $this->bandFor($trip->user);
        $rate = $zone !== null && $band !== null ? $this->rate($zone, $band) : null;
        $class = $band?->classFor($trip->flight_hours === null ? null : (float) $trip->flight_hours) ?? 'economy';
        $days = $trip->days();
        $nights = $trip->hotel_nights;

        $missing = match (true) {
            $zone === null => 'No zone of the travel policy lists '.$trip->country.'.',
            $band === null => 'Their grade is in no band of the travel policy.',
            $rate === null => 'The travel policy has no rates for this zone and band.',
            default => null,
        };

        return [
            'zone' => $zone,
            'band' => $band,
            'days' => $days,
            'nights' => $nights,
            'per_diem_rate' => $rate === null ? null : (float) $rate->per_diem,
            'per_diem_total' => $rate === null ? null : round((float) $rate->per_diem * $days, 2),
            'hotel_cap' => $rate === null ? null : (float) $rate->hotel_cap,
            'hotel_total' => $rate === null ? null : round((float) $rate->hotel_cap * $nights, 2),
            'class' => $class,
            'class_label' => HrTravelBand::CLASSES[$class],
            'above' => HrTravelBand::rank($trip->travel_class) > HrTravelBand::rank($class),
            'missing' => $missing,
        ];
    }

    /**
     * Saves the policy tables as group HR edited them: zones, bands and rates apply to the whole group. A row whose figures changed is no longer an example. A row ticked
     * "remove" is deleted; a new zone or band is added when its name is filled in.
     *
     * @param  array<int|string, array<string, mixed>>  $zones  Keyed by id, or "new".
     * @param  array<int|string, array<string, mixed>>  $bands  Keyed by id, or "new".
     * @param  array<int|string, array<int|string, array{per_diem?: mixed, hotel_cap?: mixed}>>  $rates  By zone id, then band id.
     */
    public function save(array $zones, array $bands, array $rates, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($actor);

        $changed = DB::transaction(function () use ($zones, $bands, $rates): int {
            $changed = 0;

            foreach ($zones as $key => $input) {
                $changed += $this->saveRow(HrTravelZone::class, $key, $input, fn (array $row): array => [
                    'name' => trim((string) ($row['name'] ?? '')),
                    'countries' => $this->normaliseCountries((string) ($row['countries'] ?? '')),
                    'secondment_daily_rate' => number_format((float) ($row['secondment_daily_rate'] ?? 0), 2, '.', ''),
                ]);
            }

            foreach ($bands as $key => $input) {
                $changed += $this->saveRow(HrTravelBand::class, $key, $input, fn (array $row): array => [
                    'name' => trim((string) ($row['name'] ?? '')),
                    'grades' => trim((string) ($row['grades'] ?? '')),
                    'short_flight_class' => array_key_exists((string) ($row['short_flight_class'] ?? ''), HrTravelBand::CLASSES) ? $row['short_flight_class'] : 'economy',
                    'long_flight_class' => array_key_exists((string) ($row['long_flight_class'] ?? ''), HrTravelBand::CLASSES) ? $row['long_flight_class'] : 'economy',
                    'long_flight_hours' => ($row['long_flight_hours'] ?? '') === '' || $row['long_flight_hours'] === null ? null : number_format((float) $row['long_flight_hours'], 2, '.', ''),
                ]);
            }

            foreach ($rates as $zoneId => $ofZone) {
                foreach ($ofZone as $bandId => $input) {
                    if (! HrTravelZone::query()->whereKey($zoneId)->exists() || ! HrTravelBand::query()->whereKey($bandId)->exists()) {
                        continue;
                    }

                    $values = [
                        'per_diem' => number_format((float) ($input['per_diem'] ?? 0), 2, '.', ''),
                        'hotel_cap' => number_format((float) ($input['hotel_cap'] ?? 0), 2, '.', ''),
                    ];
                    $rate = HrTravelRate::query()->firstOrNew(['hr_travel_zone_id' => (int) $zoneId, 'hr_travel_band_id' => (int) $bandId]);

                    if (! $rate->exists || (float) $rate->per_diem !== (float) $values['per_diem'] || (float) $rate->hotel_cap !== (float) $values['hotel_cap']) {
                        $rate->fill($values + ['is_example' => false])->save();
                        $changed++;
                    }
                }
            }

            return $changed;
        });

        $this->zones = $this->bands = $this->rates = null;
        $this->audit->record('hr_travel_policy_saved', $actor, 'setting', 'hr_travel_policy', null, ['rows_changed' => $changed]);
    }

    /**
     * Saves one zone or band row and says whether it changed anything.
     *
     * @param  class-string<HrTravelZone|HrTravelBand>  $model
     * @param  array<string, mixed>  $input
     * @param  callable(array<string, mixed>): array<string, mixed>  $values
     */
    private function saveRow(string $model, int|string $key, array $input, callable $values): int
    {
        $row = $key === 'new' ? null : $model::query()->find((int) $key);

        if ($key !== 'new' && $row === null) {
            return 0;
        }

        if ($row !== null && ! empty($input['remove'])) {
            $row->delete();

            return 1;
        }

        $attributes = $values($input);

        if ($attributes['name'] === '') {
            if ($row === null) {
                return 0;
            }

            throw new LeaveDenied('Every zone and band needs a name.');
        }

        if ($row === null) {
            $model::query()->create($attributes + ['sort_order' => (int) $model::query()->max('sort_order') + 1]);

            return 1;
        }

        $row->fill($attributes);

        if (! $row->isDirty()) {
            return 0;
        }

        $row->is_example = false;
        $row->save();

        return 1;
    }

    /** Country codes as a tidy list: upper case, separated by commas, each once. */
    private function normaliseCountries(string $countries): string
    {
        $codes = array_unique(array_filter(array_map(fn (string $code): string => strtoupper(trim($code)), preg_split('/[\s,;]+/', $countries) ?: [])));

        foreach ($codes as $code) {
            if ($code !== HrTravelZone::ANY_OTHER && preg_match('/^[A-Z]{2}$/', $code) !== 1) {
                throw new LeaveDenied('List countries by their two-letter codes, such as AE or GB, or * for every other country. "'.$code.'" is not one.');
            }
        }

        return implode(',', $codes);
    }
}
