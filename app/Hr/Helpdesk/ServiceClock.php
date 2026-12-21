<?php

namespace App\Hr\Helpdesk;

use App\Hr\WorkingCalendar;
use App\Models\HrRequest;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The service targets of an HR request, counted in office time: 09:00 to 18:00 in Dubai on the working days of the
 * office calendar. A first response is due so many office hours after the request is raised; a resolution is due at
 * the close of the office so many working days after it. Time the request spends waiting for the person, or resolved,
 * is given back to the resolution target when work starts again.
 */
final class ServiceClock
{
    public const OPENS_MINUTE = 9 * 60;

    public const CLOSES_MINUTE = 18 * 60;

    public const MINUTES_PER_DAY = self::CLOSES_MINUTE - self::OPENS_MINUTE;

    /** A target is "due soon" once less than this share of it is left. */
    public const DUE_SOON_SHARE = 0.25;

    public const ON_TIME = 'on_time';

    public const DUE_SOON = 'due_soon';

    public const LATE = 'late';

    public function __construct(private readonly WorkingCalendar $calendar) {}

    public function responseDue(CarbonInterface $raisedAt, int $hours): CarbonImmutable
    {
        return $this->calendar->addWorkingHours($raisedAt, $hours)->utc();
    }

    /** The close of the office on the day that is $days working days after the request was raised. */
    public function resolutionDue(CarbonInterface $raisedAt, int $days): CarbonImmutable
    {
        return $this->calendar->addWorkingDays($raisedAt, $days)->addMinutes(self::CLOSES_MINUTE)->utc();
    }

    /** Office minutes from $from to $to; zero when $to is not later. */
    public function minutesBetween(CarbonInterface $from, CarbonInterface $to): int
    {
        $cursor = CarbonImmutable::instance($from)->setTimezone(WorkingCalendar::TIMEZONE);
        $end = CarbonImmutable::instance($to)->setTimezone(WorkingCalendar::TIMEZONE);
        $minutes = 0;

        while ($cursor->lessThan($end)) {
            $dayOpen = $cursor->startOfDay()->addMinutes(self::OPENS_MINUTE);
            $dayClose = $cursor->startOfDay()->addMinutes(self::CLOSES_MINUTE);

            if ($this->calendar->isWorkingDay($cursor)) {
                $start = $cursor->max($dayOpen);
                $stop = $end->min($dayClose);
                if ($start->lessThan($stop)) {
                    $minutes += (int) $start->diffInMinutes($stop, true);
                }
            }

            $cursor = $cursor->startOfDay()->addDay();
        }

        return $minutes;
    }

    /**
     * The resolution target once work starts again at $now: whatever office time was left when the clock stopped is
     * counted from $now. A target already missed when the clock stopped stays where it was.
     */
    public function resumedDue(HrRequest $request, CarbonInterface $now): ?CarbonImmutable
    {
        $due = $request->resolution_due_at;
        $stopped = $request->clock_stopped_at;

        if ($due === null || $stopped === null || $stopped->greaterThanOrEqualTo($due)) {
            return $due;
        }

        return $this->calendar->addWorkingHours($now, $this->minutesBetween($stopped, $due) / 60)->utc();
    }

    /**
     * Where the request stands against its targets: the worse of the first response and the resolution while it is
     * being worked on, and how it ended once it is resolved.
     *
     * @return array{state: string, label: string, pill: string, note: string}
     */
    public function standing(HrRequest $request, CarbonInterface $now): array
    {
        if (! $request->isActive()) {
            return $this->resolvedOnTime($request)
                ? ['state' => self::ON_TIME, 'label' => 'Resolved on time', 'pill' => 'pill-green', 'note' => '']
                : ['state' => self::LATE, 'label' => 'Resolved late', 'pill' => 'pill-red', 'note' => ''];
        }

        $states = [];

        if ($request->first_responded_at === null && $request->first_response_due_at !== null) {
            $states[] = [
                $this->state($now, $request->first_response_due_at, $request->response_hours * 60),
                'First reply due '.self::moment($request->first_response_due_at),
            ];
        }

        if ($request->resolution_due_at !== null) {
            $stopped = $request->clock_stopped_at;
            $states[] = [
                $this->state($stopped ?? $now, $request->resolution_due_at, $request->resolution_days * self::MINUTES_PER_DAY),
                $stopped !== null ? 'Clock stopped while waiting for the person' : 'To resolve by '.self::moment($request->resolution_due_at),
            ];
        }

        $rank = [self::ON_TIME => 0, self::DUE_SOON => 1, self::LATE => 2];
        usort($states, fn (array $a, array $b): int => $rank[$b[0]] <=> $rank[$a[0]]);
        [$state, $note] = $states[0] ?? [self::ON_TIME, ''];

        return [
            'state' => $state,
            'label' => [self::ON_TIME => 'On time', self::DUE_SOON => 'Due soon', self::LATE => 'Late'][$state],
            'pill' => [self::ON_TIME => 'pill-green', self::DUE_SOON => 'pill-amber', self::LATE => 'pill-red'][$state],
            'note' => $note,
        ];
    }

    public function isLate(HrRequest $request, CarbonInterface $now): bool
    {
        return $this->standing($request, $now)['state'] === self::LATE;
    }

    /** Resolved before its target ran out, counting the clock as stopped from the moment it last stopped. */
    public function resolvedOnTime(HrRequest $request): bool
    {
        $ended = $request->clock_stopped_at ?? $request->resolved_at ?? $request->closed_at;

        return $ended === null || $request->resolution_due_at === null || $ended->lessThanOrEqualTo($request->resolution_due_at);
    }

    public function responseBreached(HrRequest $request, CarbonInterface $now): bool
    {
        return $request->isActive() && $request->first_responded_at === null
            && $request->first_response_due_at !== null && $request->first_response_due_at->lessThan($now);
    }

    /** The resolution target has run out while the request is being worked on; a stopped clock breaches nothing. */
    public function resolutionBreached(HrRequest $request, CarbonInterface $now): bool
    {
        return $request->isActive() && $request->clock_stopped_at === null
            && $request->resolution_due_at !== null && $request->resolution_due_at->lessThan($now);
    }

    public static function moment(CarbonInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->setTimezone(WorkingCalendar::TIMEZONE)->format('D j M, H:i');
    }

    private function state(CarbonInterface $at, CarbonInterface $due, int $targetMinutes): string
    {
        if ($due->lessThan($at)) {
            return self::LATE;
        }

        return $this->minutesBetween($at, $due) < $targetMinutes * self::DUE_SOON_SHARE ? self::DUE_SOON : self::ON_TIME;
    }
}
