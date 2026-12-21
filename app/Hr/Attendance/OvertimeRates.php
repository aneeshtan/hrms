<?php

namespace App\Hr\Attendance;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveRules\LeaveCalendar;
use App\Hr\Org\Organisation;
use App\Hr\Shifts\ShiftFor;
use App\Models\HrAttendanceDay;
use App\Models\HrCompany;
use App\Models\User;
use App\Settings\SettingsStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The rates approved overtime is paid at, per company: one for overtime on a working day, one for work on a rest day
 * (a weekend day or a rostered day off) and one for work on a public holiday, as multiples of the hourly basic
 * (basic ÷ 240). A branch without its own rates follows its company's. A company with no rates saved pays all
 * overtime at the one rate of its overtime pay component, exactly as before.
 */
final class OvertimeRates
{
    public const SETTING = 'hr_overtime_rates';

    public const WEEKDAY = 'weekday';

    public const REST_DAY = 'rest_day';

    public const HOLIDAY = 'holiday';

    /** @var array<string, array{label: string, default: float}> */
    public const BANDS = [
        self::WEEKDAY => ['label' => 'Working day', 'default' => 1.25],
        self::REST_DAY => ['label' => 'Rest day', 'default' => 1.5],
        self::HOLIDAY => ['label' => 'Public holiday', 'default' => 1.5],
    ];

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly Organisation $organisation,
        private readonly HrAccess $access,
        private readonly AuditLogger $audit,
        private readonly ShiftFor $shifts,
        private readonly LeaveCalendar $calendar,
    ) {}

    /**
     * The rates of a company, its own or its parent company's; null when none are saved.
     *
     * @return array<string, float>|null
     */
    public function ratesFor(?int $companyId): ?array
    {
        if ($companyId === null) {
            return null;
        }

        $saved = (array) ($this->settings->get(self::SETTING, [])['companies'] ?? []);
        $own = $saved[(string) $companyId] ?? null;

        if ($own === null) {
            $parentId = $this->organisation->companies()->get($companyId)?->parent_id;
            $own = $parentId === null ? null : ($saved[(string) $parentId] ?? null);
        }

        if (! is_array($own)) {
            return null;
        }

        return array_map(fn (string $band): float => (float) ($own[$band] ?? self::BANDS[$band]['default']), array_combine(array_keys(self::BANDS), array_keys(self::BANDS)));
    }

    /**
     * Saves a company's rates, or clears them with null so one rate pays all overtime again.
     *
     * @param  array<string, float|int|string>|null  $rates
     */
    public function save(HrCompany $company, ?array $rates, User $actor): void
    {
        $this->access->authorizeCompany($actor, $company);
        $saved = (array) $this->settings->get(self::SETTING, []);
        $companies = (array) ($saved['companies'] ?? []);
        $before = $companies[(string) $company->id] ?? null;

        if ($rates === null) {
            unset($companies[(string) $company->id]);
        } else {
            $clean = [];

            foreach (array_keys(self::BANDS) as $band) {
                $rate = round((float) ($rates[$band] ?? self::BANDS[$band]['default']), 2);

                if ($rate < 1 || $rate > 5) {
                    throw new LeaveDenied('An overtime rate is between 1 and 5 times the hourly basic.');
                }

                $clean[$band] = $rate;
            }

            $companies[(string) $company->id] = $clean;
        }

        $this->settings->set(self::SETTING, ['companies' => $companies], $actor);
        $this->audit->record('hr_overtime_rates_saved', $actor, 'hr_company', $company->id, $before === null ? null : ['rates' => $before], ['rates' => $companies[(string) $company->id] ?? null]);
    }

    /** The band of a day's overtime for the person: public holiday, rest day or working day. */
    public function bandOf(User $person, CarbonImmutable $date): string
    {
        $date = CarbonImmutable::parse($date->toDateString(), 'UTC');
        $key = $date->toDateString();
        $daysOff = $this->calendar->daysOff($person, $date, $date);

        if (($daysOff[$key] ?? '') !== '') {
            return self::HOLIDAY;
        }

        return AttendanceBook::isWorkingDay($this->shifts->day($person, $date), $key, $daysOff) ? self::WEEKDAY : self::REST_DAY;
    }

    /**
     * Approved overtime hours split into the bands of the person's company, or an empty list when the company pays
     * all overtime at one rate. Hours not tied to a day given (the month's total beyond them) count as a working day.
     *
     * @param  Collection<int, HrAttendanceDay>  $days  Days of approved overtime counted in the run.
     * @return list<array{band: string, label: string, hours: float, rate: float}>
     */
    public function split(User $person, Collection $days, float $totalHours, ?int $companyId = null): array
    {
        $rates = $this->ratesFor($person->employeeProfile?->company_id ?? $companyId);

        if ($rates === null || $totalHours <= 0) {
            return [];
        }

        $hours = array_fill_keys(array_keys(self::BANDS), 0.0);

        foreach ($days as $day) {
            $hours[$this->bandOf($person, $day->work_date)] += round(((int) $day->overtime_approved_minutes) / 60, 2);
        }

        $hours[self::WEEKDAY] = max(0.0, $hours[self::WEEKDAY] + $totalHours - array_sum($hours));
        $bands = [];

        foreach ($hours as $band => $value) {
            $value = round($value, 2);

            if ($value > 0) {
                $bands[] = ['band' => $band, 'label' => self::BANDS[$band]['label'], 'hours' => $value, 'rate' => $rates[$band]];
            }
        }

        return $bands;
    }
}
