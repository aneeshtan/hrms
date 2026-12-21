<?php

namespace Database\Seeders\HrmsDemo;

use Carbon\CarbonImmutable;

/**
 * Public holidays of the demo's six countries for any year. Fixed dates are exact; holidays that follow the lunar
 * calendars (Eid, Diwali, Lunar New Year, Vesak) use the expected dates for 2024 to 2030 and move about eleven days a
 * year earlier outside that range, which is close enough for sample data.
 */
final class Holidays
{
    /** @var array<string, array<int, string>> */
    private const LUNAR = [
        'fitr' => [2024 => '04-10', 2025 => '03-30', 2026 => '03-20', 2027 => '03-10', 2028 => '02-27', 2029 => '02-14', 2030 => '02-04'],
        'adha' => [2024 => '06-16', 2025 => '06-06', 2026 => '05-27', 2027 => '05-16', 2028 => '05-05', 2029 => '04-24', 2030 => '04-13'],
        'hijri' => [2024 => '07-07', 2025 => '06-26', 2026 => '06-16', 2027 => '06-06', 2028 => '05-25', 2029 => '05-14', 2030 => '05-03'],
        'mawlid' => [2024 => '09-15', 2025 => '09-04', 2026 => '08-25', 2027 => '08-14', 2028 => '08-03', 2029 => '07-24', 2030 => '07-13'],
        'diwali' => [2024 => '10-31', 2025 => '10-20', 2026 => '11-08', 2027 => '10-29', 2028 => '10-17', 2029 => '11-05', 2030 => '10-26'],
        'holi' => [2024 => '03-25', 2025 => '03-14', 2026 => '03-04', 2027 => '03-22', 2028 => '03-11', 2029 => '03-01', 2030 => '03-20'],
        'cny' => [2024 => '02-10', 2025 => '01-29', 2026 => '02-17', 2027 => '02-06', 2028 => '01-26', 2029 => '02-13', 2030 => '02-03'],
        'vesak' => [2024 => '05-22', 2025 => '05-12', 2026 => '05-31', 2027 => '05-20', 2028 => '05-09', 2029 => '05-27', 2030 => '05-16'],
    ];

    /**
     * The holidays of a country in a year, by date.
     *
     * @return array<string, string>
     */
    public static function of(string $country, int $year): array
    {
        $days = [];
        $add = function (CarbonImmutable|string $date, string $name) use (&$days, $year): void {
            $date = is_string($date) ? CarbonImmutable::parse($year.'-'.$date) : $date;

            if ($date->year === $year && ! isset($days[$date->toDateString()])) {
                $days[$date->toDateString()] = $name;
            }
        };
        $lunar = fn (string $key): CarbonImmutable => self::lunar($key, $year);
        $easter = self::easter($year);

        switch ($country) {
            case 'AE':
                $add('01-01', "New Year's Day");
                foreach ([0, 1, 2] as $offset) {
                    $add($lunar('fitr')->addDays($offset), 'Eid al-Fitr');
                }
                $add($lunar('adha')->subDay(), 'Arafat Day');
                foreach ([0, 1, 2] as $offset) {
                    $add($lunar('adha')->addDays($offset), 'Eid al-Adha');
                }
                $add($lunar('hijri'), 'Islamic New Year');
                $add($lunar('mawlid'), "Prophet Muhammad's Birthday");
                $add('12-01', 'Commemoration Day');
                $add('12-02', 'National Day');
                $add('12-03', 'National Day holiday');
                break;
            case 'SA':
                $add('02-22', 'Founding Day');
                foreach ([0, 1, 2, 3] as $offset) {
                    $add($lunar('fitr')->addDays($offset), 'Eid al-Fitr');
                }
                $add($lunar('adha')->subDay(), 'Arafat Day');
                foreach ([0, 1, 2, 3] as $offset) {
                    $add($lunar('adha')->addDays($offset), 'Eid al-Adha');
                }
                $add('09-23', 'Saudi National Day');
                break;
            case 'GB':
                $add(self::weekdayOnOrAfter(CarbonImmutable::create($year, 1, 1)), "New Year's Day");
                $add($easter->subDays(2), 'Good Friday');
                $add($easter->addDay(), 'Easter Monday');
                $add(self::firstMonday($year, 5), 'Early May bank holiday');
                $add(self::lastMonday($year, 5), 'Spring bank holiday');
                $add(self::lastMonday($year, 8), 'Summer bank holiday');
                $christmas = self::weekdayOnOrAfter(CarbonImmutable::create($year, 12, 25));
                $add($christmas, 'Christmas Day');
                $add(self::weekdayOnOrAfter($christmas->addDay()), 'Boxing Day');
                break;
            case 'IN':
                $add('01-26', 'Republic Day');
                $add($lunar('holi'), 'Holi');
                $add($lunar('fitr'), 'Eid al-Fitr');
                $add('05-01', 'Labour Day');
                $add('08-15', 'Independence Day');
                $add('10-02', 'Gandhi Jayanti');
                $add($lunar('diwali'), 'Diwali');
                $add($lunar('diwali')->addDay(), 'Diwali (second day)');
                $add('12-25', 'Christmas Day');
                break;
            case 'SG':
                $add('01-01', "New Year's Day");
                $add($lunar('cny'), 'Chinese New Year');
                $add($lunar('cny')->addDay(), 'Chinese New Year (second day)');
                $add($easter->subDays(2), 'Good Friday');
                $add($lunar('fitr'), 'Hari Raya Puasa');
                $add('05-01', 'Labour Day');
                $add($lunar('vesak'), 'Vesak Day');
                $add($lunar('adha'), 'Hari Raya Haji');
                $add('08-09', 'National Day');
                $add($lunar('diwali'), 'Deepavali');
                $add('12-25', 'Christmas Day');
                break;
            case 'DE':
                $add('01-01', "New Year's Day");
                $add($easter->subDays(2), 'Good Friday');
                $add($easter->addDay(), 'Easter Monday');
                $add('05-01', 'Labour Day');
                $add($easter->addDays(39), 'Ascension Day');
                $add($easter->addDays(50), 'Whit Monday');
                $add('10-03', 'German Unity Day');
                $add('12-25', 'Christmas Day');
                $add('12-26', 'Second Day of Christmas');
                break;
        }

        ksort($days);

        return $days;
    }

    private static function lunar(string $key, int $year): CarbonImmutable
    {
        $known = self::LUNAR[$key];

        if (isset($known[$year])) {
            return CarbonImmutable::parse($year.'-'.$known[$year]);
        }

        $base = $year < 2024 ? 2024 : 2030;
        $date = CarbonImmutable::parse($base.'-'.$known[$base]);
        $solar = in_array($key, ['diwali', 'holi', 'cny', 'vesak'], true);
        $shifted = $solar ? $date->addYears($year - $base) : $date->addDays((int) round(($year - $base) * 354.37));

        return $shifted->year === $year ? $shifted : CarbonImmutable::create($year, $date->month, min($date->day, 28));
    }

    /** Easter Sunday by the anonymous Gregorian computus. */
    private static function easter(int $year): CarbonImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return CarbonImmutable::create($year, $month, $day);
    }

    private static function weekdayOnOrAfter(CarbonImmutable $date): CarbonImmutable
    {
        while ($date->isWeekend()) {
            $date = $date->addDay();
        }

        return $date;
    }

    private static function firstMonday(int $year, int $month): CarbonImmutable
    {
        $date = CarbonImmutable::create($year, $month, 1);

        while (! $date->isMonday()) {
            $date = $date->addDay();
        }

        return $date;
    }

    private static function lastMonday(int $year, int $month): CarbonImmutable
    {
        $date = CarbonImmutable::create($year, $month, 1)->endOfMonth()->startOfDay();

        while (! $date->isMonday()) {
            $date = $date->subDay();
        }

        return $date;
    }
}
