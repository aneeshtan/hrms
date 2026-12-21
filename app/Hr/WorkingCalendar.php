<?php

namespace App\Hr;

use App\Audit\AuditLogger;
use App\Models\User;
use App\Settings\SettingsStore;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * The office's working days: Monday to Friday in the office's time zone, less the holidays an administrator lists.
 *
 * Every day is the office's date of the moment given, so a UTC timestamp late in the evening counts on the next day.
 * Holidays are kept in the settings table under `kpi_calendar` as {"holidays": [{"date": "Y-m-d", "name": "..."}]}.
 */
final class WorkingCalendar
{
    public const SETTING = 'kpi_calendar';

    public const TIMEZONE = 'Asia/Dubai';

    /** The most holidays kept, a few years' worth. */
    public const MAX_HOLIDAYS = 200;

    /** @var array<string, string>|null Holiday names by Y-m-d, read once per instance. */
    private ?array $holidayIndex = null;

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * The listed holidays, earliest first.
     *
     * @return list<array{date: string, name: string}>
     */
    public function holidays(): array
    {
        $holidays = [];

        foreach ($this->holidayIndex() as $date => $name) {
            $holidays[] = ['date' => $date, 'name' => $name];
        }

        return $holidays;
    }

    public function isHoliday(CarbonInterface $day): bool
    {
        return isset($this->holidayIndex()[self::local($day)->toDateString()]);
    }

    /** Monday to Friday in Dubai, and not a listed holiday. */
    public function isWorkingDay(CarbonInterface $day): bool
    {
        $local = self::local($day);

        return $local->dayOfWeekIso <= 5 && ! isset($this->holidayIndex()[$local->toDateString()]);
    }

    /**
     * Whole working days elapsed from $start to $end: the working days after $start's date, up to and including
     * $end's date. The same day is 0, Monday to Tuesday is 1, Friday to Monday is 1. Zero when $end is not later.
     *
     * A deadline of N working days is met when workingDaysBetween(submitted, decided) <= N.
     */
    public function workingDaysBetween(CarbonInterface $start, CarbonInterface $end): int
    {
        $day = self::local($start)->startOfDay();
        $last = self::local($end)->startOfDay();
        $count = 0;

        while ($day->lessThan($last)) {
            $day = $day->addDay();
            if ($this->isWorkingDay($day)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * The Dubai day (at midnight) that is $days working days after $from's date, so that
     * workingDaysBetween($from, addWorkingDays($from, $days)) === $days. A deadline falls at the end of that day.
     */
    public function addWorkingDays(CarbonInterface $from, int $days): CarbonImmutable
    {
        $day = self::local($from)->startOfDay();

        while ($days > 0) {
            $day = $day->addDay();
            if ($this->isWorkingDay($day)) {
                $days--;
            }
        }

        return $day;
    }

    /**
     * The moment $hours office hours after $from, counting only working days between $opens and $closes in Dubai.
     * A start outside office hours counts from the next opening: a lead at 22:00 on Thursday with two hours to answer
     * is due at 11:00 on Friday, and one at 17:30 on Friday is due at 10:30 on Monday.
     */
    public function addWorkingHours(CarbonInterface $from, float $hours, string $opens = '09:00', string $closes = '18:00'): CarbonImmutable
    {
        [$openMinute, $closeMinute] = [self::minuteOfDay($opens, 9 * 60), self::minuteOfDay($closes, 18 * 60)];
        if ($closeMinute <= $openMinute) {
            [$openMinute, $closeMinute] = [9 * 60, 18 * 60];
        }

        $remaining = (int) round(max(0.0, $hours) * 60);
        $cursor = self::local($from)->startOfMinute();

        while (true) {
            $dayOpen = $cursor->startOfDay()->addMinutes($openMinute);
            $dayClose = $cursor->startOfDay()->addMinutes($closeMinute);

            if (! $this->isWorkingDay($cursor) || $cursor->greaterThanOrEqualTo($dayClose)) {
                $cursor = $cursor->startOfDay()->addDay()->addMinutes($openMinute);

                continue;
            }
            if ($cursor->lessThan($dayOpen)) {
                $cursor = $dayOpen;
            }

            $left = (int) $cursor->diffInMinutes($dayClose, true);
            if ($remaining <= $left) {
                return $cursor->addMinutes($remaining);
            }

            $remaining -= $left;
            $cursor = $cursor->startOfDay()->addDay()->addMinutes($openMinute);
        }
    }

    /** The last working day before $day's date, at midnight in Dubai. */
    public function previousWorkingDay(CarbonInterface $day): CarbonImmutable
    {
        $previous = self::local($day)->startOfDay()->subDay();

        while (! $this->isWorkingDay($previous)) {
            $previous = $previous->subDay();
        }

        return $previous;
    }

    /**
     * Replaces the holiday list. Each entry is {date: Y-m-d, name}; a duplicate date keeps its last name, and the
     * list is stored sorted.
     *
     * @param  list<array{date?: mixed, name?: mixed}>  $holidays
     * @return list<array{date: string, name: string}>
     *
     * @throws InvalidArgumentException when a date is not a real date or the list is too long
     */
    public function saveHolidays(array $holidays, User $actor): array
    {
        $index = [];

        foreach ($holidays as $holiday) {
            $date = trim((string) ($holiday['date'] ?? ''));
            $name = trim((string) ($holiday['name'] ?? ''));

            if ($date === '' && $name === '') {
                continue;
            }

            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                throw new InvalidArgumentException("\"{$date}\" is not a date. Write holidays as YYYY-MM-DD.");
            }

            $index[$date] = mb_substr($name === '' ? 'Holiday' : $name, 0, 100);
        }

        if (count($index) > self::MAX_HOLIDAYS) {
            throw new InvalidArgumentException('List at most '.self::MAX_HOLIDAYS.' holidays.');
        }

        ksort($index);
        $before = $this->holidays();
        $this->holidayIndex = $index;
        $after = $this->holidays();

        $this->settings->set(self::SETTING, ['holidays' => $after], $actor);
        $this->audit->record('kpi_calendar_saved', $actor, 'setting', self::SETTING, ['holidays' => $before], ['holidays' => $after]);

        return $after;
    }

    /** @return array<string, string> */
    private function holidayIndex(): array
    {
        if ($this->holidayIndex !== null) {
            return $this->holidayIndex;
        }

        $stored = $this->settings->get(self::SETTING, []);
        $index = [];

        foreach ((array) ($stored['holidays'] ?? []) as $holiday) {
            $date = (string) ($holiday['date'] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
                $index[$date] = (string) ($holiday['name'] ?? 'Holiday');
            }
        }

        ksort($index);

        return $this->holidayIndex = $index;
    }

    /** Minutes after midnight for "HH:MM", or $default when the text is not a time. */
    private static function minuteOfDay(string $time, int $default): int
    {
        if (preg_match('/^(\d{1,2}):(\d{2})$/', trim($time), $match) !== 1 || (int) $match[1] > 23 || (int) $match[2] > 59) {
            return $default;
        }

        return (int) $match[1] * 60 + (int) $match[2];
    }

    private static function local(CarbonInterface $moment): CarbonImmutable
    {
        return CarbonImmutable::instance($moment)->setTimezone(self::TIMEZONE);
    }
}
