<?php

namespace App\Hr\LeaveRules;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Org\Organisation;
use App\Hr\WorkingCalendar;
use App\Models\HrCompany;
use App\Models\HrHoliday;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * How the days of a leave request are counted for one person. Someone placed in a company follows that company: its
 * working week (Monday to Friday, Monday to Saturday or Sunday to Thursday), whether leave is counted in working or
 * calendar days, and the confirmed public holidays of its country. Someone with no company is counted as always:
 * Monday to Friday less the holidays on the office calendar (KPIs → Calendar).
 */
final class LeaveCalendar
{
    /** ISO weekdays (1 = Monday, 7 = Sunday) worked under each pattern. */
    private const WORKED = ['mon_fri' => [1, 2, 3, 4, 5], 'mon_sat' => [1, 2, 3, 4, 5, 6], 'sun_thu' => [7, 1, 2, 3, 4]];

    /** @var array<string, array<string, string>> Confirmed holiday names by Y-m-d, per country, read once per instance. */
    private array $confirmed = [];

    public function __construct(
        private readonly WorkingCalendar $calendar,
        private readonly Organisation $organisation,
        private readonly AuditLogger $audit,
        private readonly RulesAccess $rulesAccess,
    ) {}

    /**
     * The days a request from $start to $end uses, both included; half of one for a half day.
     *
     * @param  string  $counting  "working", "calendar", or "inherit" to follow the person's company.
     */
    public function days(User $person, CarbonImmutable $start, CarbonImmutable $end, bool $halfDay = false, string $counting = 'inherit'): float
    {
        $company = $this->organisation->companyOf($person);
        $calendarDays = ($counting === 'inherit' ? ($company?->leave_counting ?? 'working') : $counting) === 'calendar';
        $count = 0;

        for ($day = $start; $day->lessThanOrEqualTo($end); $day = $day->addDay()) {
            if ($calendarDays || $this->works($company, $day)) {
                $count++;
            }
        }

        return $halfDay && $count === 1 ? 0.5 : (float) $count;
    }

    /** Drops what this instance remembers, so the next count reads the holidays and the companies again. */
    public function forget(): void
    {
        $this->confirmed = [];
        $this->organisation->forget();
    }

    /** Whether the person's working week and holidays make this a day off: a weekend day or a public holiday. */
    public function isDayOff(User $person, CarbonImmutable $day): bool
    {
        return ! $this->works($this->organisation->companyOf($person), $day);
    }

    /**
     * The person's days off from $start to $end, both included: weekend days of their working week and public
     * holidays, with the holiday's name. Lets the leave form count a request's days while it is filled in, the same
     * way days() counts them when it is sent.
     *
     * @return array<string, string> Y-m-d => the holiday's name, or '' for a weekend day.
     */
    public function daysOff(User $person, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $company = $this->organisation->companyOf($person);
        $holidays = $company === null
            ? collect($this->calendar->holidays())->pluck('name', 'date')->all()
            : $this->confirmedHolidays($company->country);
        $off = [];

        for ($day = $start; $day->lessThanOrEqualTo($end); $day = $day->addDay()) {
            if (! $this->works($company, $day)) {
                $off[$day->toDateString()] = (string) ($holidays[$day->toDateString()] ?? '');
            }
        }

        return $off;
    }

    /** Whether this person's leave is counted in calendar days rather than working days, as their company sets. */
    public function countsCalendarDays(User $person): bool
    {
        return $this->organisation->companyOf($person)?->leave_counting === 'calendar';
    }

    /** One sentence saying how this person's leave is counted, for the HR Centre page. */
    public function describe(User $person): string
    {
        $company = $this->organisation->companyOf($person);

        if ($company === null) {
            return 'Leave is counted in working days: Monday to Friday, less the public holidays on the office calendar.';
        }

        return $company->leave_counting === 'calendar'
            ? 'Leave at '.$company->name.' is counted in calendar days: every day from the first to the last, weekends and public holidays included.'
            : 'Leave at '.$company->name.' is counted in working days: '.(HrCompany::WORK_PATTERNS[$company->work_pattern] ?? 'Monday to Friday').', less the public holidays of the country.';
    }

    /**
     * Every holiday HR entered, grouped by country and then year, earliest first.
     *
     * @return Collection<string, Collection<int, Collection<int, HrHoliday>>>
     */
    public function listing(): Collection
    {
        return HrHoliday::query()->orderBy('country')->orderBy('date')->get()
            ->groupBy('country')
            ->map(fn (Collection $ofCountry): Collection => $ofCountry->groupBy(fn (HrHoliday $holiday): int => $holiday->date->year));
    }

    /**
     * Adds the holidays pasted for a country, one per line as "YYYY-MM-DD Name". A date already listed keeps its
     * status and takes the new name; new dates wait as drafts until the year is confirmed. A country's holidays are
     * changed only by HR who look after all of it (RulesAccess).
     *
     * @return int How many lines were read.
     */
    public function paste(string $country, string $text, User $actor): int
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $country = strtoupper($country);
        $this->rulesAccess->authorizeCountry($actor, $country);
        $entries = [];

        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[\s,;:\-]+(.*))?$/u', $line, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                throw new LeaveDenied('"'.mb_substr($line, 0, 60).'" is not a holiday line. Write each one as YYYY-MM-DD and the name, for example 2027-12-02 National Day.');
            }

            $name = trim((string) ($m[4] ?? ''));
            $entries[$m[1].'-'.$m[2].'-'.$m[3]] = mb_substr($name === '' ? 'Holiday' : $name, 0, 100);
        }

        if ($entries === []) {
            throw new LeaveDenied('Paste at least one holiday, as YYYY-MM-DD and the name.');
        }

        $existing = HrHoliday::query()->where('country', $country)->get()->keyBy(fn (HrHoliday $holiday): string => $holiday->date->toDateString());

        foreach ($entries as $date => $name) {
            $holiday = $existing->get($date) ?? new HrHoliday(['country' => $country, 'date' => $date]);
            $holiday->name = $name;
            $holiday->save();
        }

        unset($this->confirmed[$country]);
        $this->audit->record('hr_holidays_saved', $actor, 'hr_holiday', null, null, ['country' => $country, 'holidays' => $entries]);

        return count($entries);
    }

    /**
     * Confirms every draft holiday of a country in one year, so they are left out of working-day counts from now on.
     *
     * @return int How many holidays were confirmed.
     */
    public function confirmYear(string $country, int $year, User $actor): int
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $country = strtoupper($country);
        $this->rulesAccess->authorizeCountry($actor, $country);

        $confirmed = HrHoliday::query()
            ->where('country', $country)
            ->where('status', HrHoliday::DRAFT)
            ->whereBetween('date', [$year.'-01-01', $year.'-12-31'])
            ->update(['status' => HrHoliday::CONFIRMED]);

        unset($this->confirmed[$country]);
        $this->audit->record('hr_holidays_confirmed', $actor, 'hr_holiday', null, null, ['country' => $country, 'year' => $year, 'confirmed' => $confirmed]);

        return $confirmed;
    }

    public function remove(HrHoliday $holiday, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->rulesAccess->authorizeCountry($actor, $holiday->country);
        $this->audit->record('hr_holiday_removed', $actor, 'hr_holiday', $holiday->id, ['country' => $holiday->country, 'date' => $holiday->date->toDateString(), 'name' => $holiday->name, 'status' => $holiday->status]);
        unset($this->confirmed[$holiday->country]);
        $holiday->delete();
    }

    private function works(?HrCompany $company, CarbonImmutable $day): bool
    {
        if ($company === null) {
            return $this->calendar->isWorkingDay(CarbonImmutable::parse($day->toDateString().' 12:00', WorkingCalendar::TIMEZONE));
        }

        return in_array($day->dayOfWeekIso, self::WORKED[$company->work_pattern] ?? self::WORKED['mon_fri'], true)
            && ! isset($this->confirmedHolidays($company->country)[$day->toDateString()]);
    }

    /** @return array<string, string> */
    private function confirmedHolidays(string $country): array
    {
        return $this->confirmed[$country] ??= HrHoliday::query()
            ->where('country', $country)
            ->where('status', HrHoliday::CONFIRMED)
            ->get()
            ->mapWithKeys(fn (HrHoliday $holiday): array => [$holiday->date->toDateString() => $holiday->name])
            ->all();
    }
}
