<?php

namespace App\Hr\Attendance;

use App\Audit\AuditLogger;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Shifts\ShiftFor;
use App\Models\HrClockPunch;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Clock-in and clock-out from the phone, on the Attendance page. Only where HR turned it on for the person's company.
 * The phone gives its place once, at the moment of the punch; the punch is kept only inside the site's boundary,
 * unless the boundary is lifted for the company or the person (field staff). A punch is refused when the phone's
 * place is too rough, when its clock is far from ours, or after too many punches in a day. The time kept is the
 * site's; a punch after midnight on a night shift belongs to the shift's day. The day's first In and last Out then go
 * into the same attendance day the door scanner fills (App\Hr\Attendance\PunchDays).
 *
 * Only the person and HR who look after them see where a punch was made.
 */
final class ClockIn
{
    /** The roughest place accepted, in metres. */
    public const MAX_ACCURACY_M = 100;

    /** How far the phone's clock may be from ours, in seconds. */
    public const MAX_SKEW_SECONDS = 300;

    /** The most punches a person makes in a day. */
    public const MAX_PER_DAY = 6;

    public function __construct(
        private readonly ClockSites $sites,
        private readonly ShiftFor $shifts,
        private readonly PunchDays $days,
        private readonly LeaveDesk $desk,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{latitude?: float|string|null, longitude?: float|string|null, accuracy?: float|string|null, client_time?: int|string|null}  $input
     *
     * @throws LeaveDenied with what to do, when the punch is refused
     */
    public function punch(User $person, array $input): HrClockPunch
    {
        $person->loadMissing('employeeProfile');
        $this->sites->forget();
        $site = $this->sites->siteFor($person);

        if ($site === null || ! $site->enabled) {
            throw new LeaveDenied('Clock-in from the phone is not on for your company. Use the door scanner.');
        }

        $anywhere = $this->sites->anywhereFor($person);
        $hasPlace = isset($input['latitude'], $input['longitude']) && $input['latitude'] !== '' && $input['longitude'] !== '';

        if (! $hasPlace && ! $anywhere) {
            throw new LeaveDenied('Your phone did not give its location. Allow location for this site and try again.');
        }

        $accuracy = isset($input['accuracy']) && $input['accuracy'] !== '' ? (int) ceil((float) $input['accuracy']) : null;

        if ($hasPlace && ($accuracy === null || $accuracy > self::MAX_ACCURACY_M)) {
            $this->refused($person, 'accuracy', $accuracy);

            throw new LeaveDenied('Your phone\'s location is too rough'.($accuracy === null ? '' : ' (within '.$accuracy.' m)').'. Turn on precise location, step near a window or outside, and try again.');
        }

        $now = CarbonImmutable::now();
        $clientTime = isset($input['client_time']) ? (int) $input['client_time'] : null;

        if ($clientTime === null || abs(intdiv($clientTime, 1000) - $now->getTimestamp()) > self::MAX_SKEW_SECONDS) {
            $this->refused($person, 'clock');

            throw new LeaveDenied('Your phone\'s clock is more than '.intdiv(self::MAX_SKEW_SECONDS, 60).' minutes off. Set it to the network time and try again.');
        }

        $distance = null;

        if ($hasPlace && $site->hasBoundary()) {
            $distance = ClockSites::distance((float) $site->latitude, (float) $site->longitude, (float) $input['latitude'], (float) $input['longitude']);
        }

        $inside = $distance !== null && $distance <= $site->radius_m;

        if (! $anywhere && ! $inside) {
            $this->refused($person, 'outside', $accuracy, $distance);

            throw new LeaveDenied('You are about '.ClockSites::describeDistance((float) $distance).' from your site, outside its '.$site->radius_m.' m boundary. Clock in when you are there.');
        }

        $local = $now->setTimezone($this->desk->timezoneFor($person));
        $workDate = $this->shifts->workDateOf($person, $local)->toDateString();
        $today = HrClockPunch::query()->where('user_id', $person->id)->whereDate('work_date', $workDate)->orderBy('punched_at')->orderBy('id')->get(['direction']);

        if ($today->count() >= self::MAX_PER_DAY) {
            $this->refused($person, 'too_many');

            throw new LeaveDenied('You have clocked in and out '.self::MAX_PER_DAY.' times today already. Ask your manager or HR to correct the day.');
        }

        $direction = $today->last()?->direction === HrClockPunch::IN ? HrClockPunch::OUT : HrClockPunch::IN;

        $punch = HrClockPunch::query()->create([
            'user_id' => $person->id,
            'company_id' => $person->employeeProfile?->company_id,
            'punched_at' => $now->utc(),
            'work_date' => $workDate,
            'local_time' => $local->format('H:i:s'),
            'direction' => $direction,
            'latitude' => $hasPlace ? number_format((float) $input['latitude'], 6, '.', '') : null,
            'longitude' => $hasPlace ? number_format((float) $input['longitude'], 6, '.', '') : null,
            'accuracy_m' => $accuracy,
            'distance_m' => $distance === null ? null : (int) round($distance),
            'inside' => $inside,
            'anywhere' => $anywhere,
            'source' => HrClockPunch::MOBILE,
        ]);

        $this->days->fromPhone($person, $workDate);
        $this->audit->record('hr_clock_punched', $person, 'hr_clock_punch', $punch->id, null, [
            'direction' => $direction,
            'work_date' => $workDate,
            'local_time' => $punch->local_time,
            'inside' => $inside,
            'anywhere' => $anywhere,
        ]);

        return $punch;
    }

    /** What the button offers next for the person today: "in", or "out" after a clock-in. */
    public function nextDirection(User $person): string
    {
        return $this->todays($person)->last()?->direction === HrClockPunch::IN ? HrClockPunch::OUT : HrClockPunch::IN;
    }

    /**
     * The person's punches of the day the next punch would belong to, earliest first.
     *
     * @return Collection<int, HrClockPunch>
     */
    public function todays(User $person): Collection
    {
        $person->loadMissing('employeeProfile');
        $local = CarbonImmutable::now($this->desk->timezoneFor($person));
        $workDate = $this->shifts->workDateOf($person, $local)->toDateString();

        return HrClockPunch::query()->where('user_id', $person->id)->whereDate('work_date', $workDate)->orderBy('punched_at')->orderBy('id')->get();
    }

    /** Audits a refused punch, without the place. */
    private function refused(User $person, string $why, ?int $accuracy = null, ?float $distance = null): void
    {
        $this->audit->record('hr_clock_refused', $person, 'user', $person->id, null, array_filter([
            'reason' => $why,
            'accuracy_m' => $accuracy,
            'distance_m' => $distance === null ? null : (int) round($distance),
        ], fn (mixed $value): bool => $value !== null));
    }
}
