<?php

namespace Database\Seeders\HrmsDemo;

use App\Hr\Attendance\ClockSites;
use App\Hr\Attendance\PunchDays;
use App\Models\HrClockPunch;
use App\Models\HrClockSite;
use App\Models\HrRosterPattern;
use App\Models\HrShift;
use App\Models\User;
use Throwable;

/**
 * Shifts and clock-in: a day and a night shift at the Sharjah warehouse with a published roster for its people (half
 * on days, half on nights, Saturday off), and clock-in from the phone turned on for Meridian Gulf Trading in Dubai,
 * with a few punches of the employee persona so the Attendance page shows them.
 */
final class ShiftsPart
{
    /** @var list<string> */
    public array $skipped = [];

    public function __construct(private readonly Demo $demo) {}

    public function run(): void
    {
        $warehouse = $this->demo->codes['MGT-SHJ'] ?? null;
        $trading = $this->demo->codes['MGT'] ?? null;

        if ($warehouse === null || $trading === null) {
            $this->skipped[] = 'Shifts: the Sharjah warehouse or Meridian Gulf Trading is missing.';

            return;
        }

        $chief = $this->demo->persona('chief');
        $day = HrShift::query()->create(['company_id' => $warehouse, 'name' => 'Day', 'starts_at' => '07:00', 'ends_at' => '16:00', 'break_minutes' => 60, 'grace_minutes' => 10, 'colour' => 'green']);
        $night = HrShift::query()->create(['company_id' => $warehouse, 'name' => 'Night', 'starts_at' => '22:00', 'ends_at' => '06:00', 'break_minutes' => 30, 'grace_minutes' => 10, 'colour' => 'purple']);
        $monday = $this->demo->today->startOfWeek()->subWeeks(2);
        $published = $this->demo->today->subWeeks(2)->setTime(9, 0);
        $index = 0;

        foreach ($this->demo->active([$warehouse]) as $person) {
            $shift = (string) ($index++ % 2 === 0 ? $day->id : $night->id);
            HrRosterPattern::query()->create([
                'user_id' => $person['id'],
                'starts_on' => $monday->toDateString(),
                'week' => ['1' => $shift, '2' => $shift, '3' => $shift, '4' => $shift, '5' => $shift, '6' => 'off', '7' => 'off'],
                'published_at' => $published,
                'created_by' => $chief->id,
            ]);
        }

        HrClockSite::query()->create(['company_id' => $trading, 'enabled' => true, 'latitude' => 25.204849, 'longitude' => 55.270783, 'radius_m' => 200, 'anywhere' => false]);
        $this->punches($this->demo->persona('employee'), $trading);
    }

    /** Yesterday in and out, and today in, a few metres from the office. */
    private function punches(User $person, int $companyId): void
    {
        $person->load('employeeProfile');
        $yesterday = $this->demo->today->subDay();

        if ($yesterday->isWeekend()) {
            $yesterday = $yesterday->previous('Friday');
        }

        foreach ([[$yesterday, '08:52:00', HrClockPunch::IN, 18], [$yesterday, '18:07:00', HrClockPunch::OUT, 41], [$this->demo->today, '08:58:00', HrClockPunch::IN, 25]] as [$date, $time, $direction, $metres]) {
            HrClockPunch::query()->create([
                'user_id' => $person->id, 'company_id' => $companyId, 'punched_at' => $date->setTimeFromTimeString($time)->subHours(4), 'work_date' => $date->toDateString(),
                'local_time' => $time, 'direction' => $direction, 'latitude' => 25.204849 + $metres / 111_000, 'longitude' => 55.270783, 'accuracy_m' => 12,
                'distance_m' => $metres, 'inside' => true, 'anywhere' => false, 'source' => HrClockPunch::MOBILE,
            ]);
        }

        try {
            app(ClockSites::class)->forget();
            app(PunchDays::class)->fromPhone($person, $yesterday->toDateString());
            app(PunchDays::class)->fromPhone($person, $this->demo->today->toDateString());
        } catch (Throwable $failure) {
            $this->skipped[] = 'Phone punches: '.$failure::class.': '.$failure->getMessage();
        }
    }
}
