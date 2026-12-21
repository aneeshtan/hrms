<?php

namespace App\Hr\Attendance;

use App\Hr\LeaveDesk;
use App\Hr\LeaveRules\LeaveCalendar;
use App\Hr\LeaveRules\LeaveTypes;
use App\Hr\LeaveStatus;
use App\Hr\Shifts\ShiftDay;
use App\Hr\Shifts\ShiftFor;
use App\Models\HrAttendanceDay;
use App\Models\HrAttendanceExplanation;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Works out each person's attendance status day by day. In order: a day before joining or after leaving is not
 * counted; a rostered day off is a day off; a rostered shift is a working day, even on a weekend, and on a public
 * holiday only when it was set for that very day; otherwise a weekend day or confirmed public holiday (the person's
 * company working week, or the office calendar) is a day off; approved leave covers the day; an accepted explanation
 * marks it explained; then the punches against the person's hours that day (App\Hr\Shifts\ShiftFor: their shift, or
 * the office hours of their company) decide present, late, left early, missing punch-out or absent. On a shift that
 * ends the next morning, the punches of the morning after belong to the shift's day.
 * A day nobody's scanner data covers yet is shown as having no data rather than as an absence, and someone with no
 * scanner ID on their file is never marked absent unless they clock in from their phone. "Today" and "now" are those of the time zone the person works in
 * (their company's, else the office's).
 */
final class AttendanceBook
{
    /** A punch-out is missing on the day itself only this many minutes after the office closes. */
    public const MISSING_OUT_AFTER_MINUTES = 120;

    public function __construct(
        private readonly LeaveCalendar $calendar,
        private readonly AttendanceSettings $settings,
        private readonly LeaveTypes $types,
        private readonly DoorStart $start,
        private readonly LeaveDesk $desk,
        private readonly ShiftFor $shifts,
        private readonly ClockSites $clockSites,
    ) {}

    /**
     * Statuses for people over a run of days, both ends included.
     *
     * @param  Collection<int, User>  $people  With employeeProfile loaded.
     * @return array<int, array<string, DayStatus>> By user id, then by Y-m-d.
     */
    public function grid(Collection $people, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $this->calendar->forget();
        $this->settings->forget();
        $this->types->forget();
        $this->desk->forget();
        $this->shifts->forget();
        $this->clockSites->forget();
        $ids = $people->pluck('id')->all();
        $range = [$from->toDateString(), $to->toDateString()];

        $days = HrAttendanceDay::query()
            ->whereIn('user_id', $ids)
            ->whereDate('work_date', '>=', $range[0])
            ->whereDate('work_date', '<=', $range[1])
            ->get()
            ->keyBy(fn (HrAttendanceDay $day): string => $day->user_id.'|'.$day->work_date->toDateString());

        $datesWithData = HrAttendanceDay::query()
            ->whereDate('work_date', '>=', $range[0])
            ->whereDate('work_date', '<=', $range[1])
            ->distinct()
            ->pluck('work_date')
            ->mapWithKeys(fn ($date): array => [substr((string) $date, 0, 10) => true])
            ->all();

        $leaves = LeaveRequest::query()
            ->whereIn('user_id', $ids)
            ->where('status', LeaveStatus::Approved->value)
            ->whereDate('starts_on', '<=', $range[1])
            ->whereDate('ends_on', '>=', $range[0])
            ->get()
            ->groupBy('user_id');

        $explanations = HrAttendanceExplanation::query()
            ->whereIn('user_id', $ids)
            ->whereDate('work_date', '>=', $range[0])
            ->whereDate('work_date', '<=', $range[1])
            ->orderBy('id')
            ->get()
            ->groupBy(fn (HrAttendanceExplanation $explanation): string => $explanation->user_id.'|'.$explanation->work_date->toDateString())
            ->map(fn (Collection $ofDay): HrAttendanceExplanation => $ofDay->firstWhere('status', HrAttendanceExplanation::ACCEPTED)
                ?? $ofDay->where('status', HrAttendanceExplanation::PENDING)->last()
                ?? $ofDay->last());

        $clocks = [];
        $grid = [];
        $hoursByPerson = $this->shifts->forPeople($people, $from, $to);

        foreach ($people as $person) {
            $zone = $this->desk->timezoneFor($person);
            $clocks[$zone] ??= (function () use ($zone): array {
                $now = CarbonImmutable::now($zone);

                return [CarbonImmutable::parse($now->toDateString(), 'UTC'), self::seconds($now->format('H:i:s'))];
            })();
            [$today, $nowSeconds] = $clocks[$zone];
            $countLate = $this->settings->countsLateness();
            $profile = $person->employeeProfile;
            $linked = ($profile?->scanner_user_id !== null && $profile->scanner_user_id !== '') || $this->clockSites->enabledFor($person);
            $personLeaves = $leaves->get($person->id, collect());
            $daysOff = $this->calendar->daysOff($person, $from, $to);

            for ($date = $from; $date->lessThanOrEqualTo($to); $date = $date->addDay()) {
                $key = $date->toDateString();
                $day = $days->get($person->id.'|'.$key);
                $explanation = $explanations->get($person->id.'|'.$key);
                $leave = $personLeaves->first(fn (LeaveRequest $request): bool => $request->starts_on->lessThanOrEqualTo($date) && $request->ends_on->greaterThanOrEqualTo($date));

                $grid[$person->id][$key] = $this->status($person, $date, $today, $nowSeconds, $hoursByPerson[$person->id][$key], $daysOff, $countLate, $linked, isset($datesWithData[$key]), $day, $leave, $explanation);
            }
        }

        return $grid;
    }

    /** One person's status on one day. */
    public function on(User $person, CarbonImmutable $date): DayStatus
    {
        $person->loadMissing('employeeProfile');

        return $this->grid(collect([$person]), $date, $date)[$person->id][$date->toDateString()];
    }

    /**
     * Whether the day is worked: the roster decides when it sets the day; otherwise the working week and holidays.
     *
     * @param  array<string, string>  $daysOff  The person's weekend days ('') and public holidays (their name).
     */
    public static function isWorkingDay(ShiftDay $hours, string $key, array $daysOff): bool
    {
        if ($hours->isOff()) {
            return false;
        }

        $offByCalendar = array_key_exists($key, $daysOff);
        $holiday = $offByCalendar && $daysOff[$key] !== '';

        if ($hours->kind === ShiftDay::SHIFT) {
            return ! $holiday || $hours->source === ShiftDay::FROM_DAY;
        }

        return ! $offByCalendar;
    }

    /**
     * @param  array<string, string>  $daysOff
     */
    private function status(User $person, CarbonImmutable $date, CarbonImmutable $today, int $nowSeconds, ShiftDay $hours, array $daysOff, bool $countLate, bool $linked, bool $hasData, ?HrAttendanceDay $day, ?LeaveRequest $leave, ?HrAttendanceExplanation $explanation): DayStatus
    {
        $key = $date->toDateString();
        $facts = [
            'firstIn' => $day?->first_in,
            'lastOut' => $day?->last_out,
            'dayId' => $day?->id,
            'overtimeClaimed' => $day?->overtime_minutes ?? 0,
            'overtimeApproved' => $day?->overtime_approved_minutes,
            'scannerExceptions' => $day?->scanner_exceptions,
            'explanation' => $explanation,
            'shiftLabel' => $hours->isRostered() ? $hours->label() : null,
        ];
        $joined = $person->employeeProfile?->joined_on;
        $left = $person->employeeProfile?->left_on;

        if (($joined !== null && $joined->toDateString() > $key) || ($left !== null && $left->toDateString() < $key)) {
            return new DayStatus($key, DayStatus::NOT_EMPLOYED, ...$facts);
        }

        if (! self::isWorkingDay($hours, $key, $daysOff)) {
            return new DayStatus($key, DayStatus::OFF, ...$facts);
        }

        if ($date->greaterThan($today)) {
            return new DayStatus($key, DayStatus::UPCOMING, ...$facts);
        }

        $scanner = $this->fromScanner($date, $today, $nowSeconds, $hours, $countLate, $linked, $hasData, $day);

        if (! $this->start->counts($key)) {
            $scanner = match ($scanner) {
                DayStatus::ABSENT => DayStatus::NOT_COUNTED,
                DayStatus::LATE, DayStatus::LEFT_EARLY, DayStatus::MISSING_OUT => DayStatus::PRESENT,
                default => $scanner,
            };
        }

        if ($leave !== null) {
            return new DayStatus($key, DayStatus::LEAVE, ...$facts, halfDayLeave: $leave->half_day, leaveLabel: $leave->type->label(),
                leavePaid: $this->paidKind($person, $leave), original: $scanner);
        }

        if ($explanation?->status === HrAttendanceExplanation::ACCEPTED) {
            return new DayStatus($key, DayStatus::EXPLAINED, ...array_merge($facts, [
                'firstIn' => $explanation->corrected_in ?? $facts['firstIn'],
                'lastOut' => $explanation->corrected_out ?? $facts['lastOut'],
            ]), original: $explanation->original_status);
        }

        return new DayStatus($key, $scanner, ...$facts);
    }

    /**
     * What the punches say about a working day with no leave and no accepted explanation. Times are counted from the
     * day's midnight, so a shift ending the next morning ends past 24:00 and "now" on the day after is past it too.
     */
    private function fromScanner(CarbonImmutable $date, CarbonImmutable $today, int $nowSeconds, ShiftDay $hours, bool $countLate, bool $linked, bool $hasData, ?HrAttendanceDay $day): string
    {
        $start = $hours->startMinute() * 60;
        $end = $hours->endMinute() * 60;
        $now = intdiv($today->getTimestamp() - $date->getTimestamp(), 86400) * 86400 + $nowSeconds;
        $at = fn (string $time): int => $hours->position($time) * 60 + (self::seconds($time) % 60);

        if ($day === null || $day->first_in === null) {
            if (! $linked) {
                return DayStatus::NOT_LINKED;
            }

            if ($day === null && ! $hasData) {
                return DayStatus::NO_DATA;
            }

            return $now <= $start + $hours->grace * 60 ? DayStatus::NOT_IN_YET : DayStatus::ABSENT;
        }

        $late = $countLate && $at($day->first_in) > $start + $hours->grace * 60;

        if ($day->last_out === null) {
            if ($now >= $end + self::MISSING_OUT_AFTER_MINUTES * 60) {
                return DayStatus::MISSING_OUT;
            }

            return $late ? DayStatus::LATE : DayStatus::PRESENT;
        }

        if ($late) {
            return DayStatus::LATE;
        }

        return $at($day->last_out) < $end ? DayStatus::LEFT_EARLY : DayStatus::PRESENT;
    }

    /**
     * How the kind of leave is paid for this person (full, half or unpaid), read the way payroll reads it. A kind no
     * longer offered counts as paid.
     *
     * @return 'full'|'half'|'unpaid'
     */
    private function paidKind(User $person, LeaveRequest $leave): string
    {
        $paid = $this->types->find($person, $leave->type->value)?->paid;

        return in_array($paid, ['half', 'unpaid'], true) ? $paid : 'full';
    }

    /** "09:15" or "09:15:30" as seconds after midnight. */
    public static function seconds(string $time): int
    {
        $parts = array_map('intval', explode(':', $time)) + [0, 0, 0];

        return $parts[0] * 3600 + $parts[1] * 60 + ($parts[2] ?? 0);
    }
}
