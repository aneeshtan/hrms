<?php

namespace App\Hr\Office;

use App\Branding\Branding;
use App\Hr\Attendance\AttendanceSettings;
use App\Hr\LeaveStatus;
use App\Hr\Shifts\ShiftDay;
use App\Hr\Shifts\ShiftFor;
use App\Models\HrAttendanceDay;
use App\Models\HrCompany;
use App\Models\HrHoliday;
use App\Models\HrThanks;
use App\Models\HrTravelRequest;
use App\Models\LeaveRequest;
use App\Models\StaffProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Today on one site (a company or branch) for the Live office page: the site's floor plan with who is in,
 * who started late, who has left for the day, who is on approved leave or travelling, who is not in yet, new joiners,
 * birthdays, work anniversaries and thanks received. Nothing else: no money, customers or mail.
 *
 * The day is the site's own business day, in its time zone (its own, its parent company's, else the brand's). A person
 * arrives with the first door scan the attendance records hold for them that day; a scan time later than the site's
 * clock now is not counted yet. Office hours and the grace before a start counts as late are the site's attendance
 * hours (App\Hr\Attendance\AttendanceSettings). Weekends of the site's working week and confirmed public holidays of
 * its country are not working days: nobody is late or missing on them. Someone whose published roster sets the day
 * (App\Hr\Shifts\ShiftFor) is read against their own shift, or not expected at all on a rostered day off.
 *
 * A past day is read back as a record, up to RECORD_DAYS ago. Snapshots are kept per site and per day, so one site's
 * people never show to a viewer of another.
 */
final class SiteLiveOffice
{
    /** Seconds a live snapshot is shared between viewers of the same site. */
    public const FRESH_FOR = 30;

    /** Seconds a past day's record is kept. */
    public const RECORD_FRESH_FOR = 300;

    /** How far back a day can be read as a record. */
    public const RECORD_DAYS = 60;

    /** Days from joining during which someone is shown as new. */
    public const NEW_FOR_DAYS = 14;

    /** People not on the floor plan listed by name at most; the rest are counted. */
    public const UNSEATED_LISTED = 60;

    private const WORKED = ['mon_fri' => [1, 2, 3, 4, 5], 'mon_sat' => [1, 2, 3, 4, 5, 6], 'sun_thu' => [7, 1, 2, 3, 4]];

    public function __construct(
        private readonly SiteFloor $floor,
        private readonly AttendanceSettings $hours,
        private readonly Branding $branding,
        private readonly ShiftFor $shifts,
    ) {}

    /** The cache key of a site's snapshot: one per site and per day, the live one apart. */
    public static function cacheKey(int $siteId, ?string $date): string
    {
        return 'hr.live-office.v1:'.$siteId.':'.($date ?? 'live');
    }

    /** The site's time zone: its own, its parent company's, else the brand's. */
    public function timezoneOf(HrCompany $site): string
    {
        $zone = $site->timezone;

        if (! self::validZone($zone) && $site->parent_id !== null) {
            $zone = HrCompany::query()->whereKey($site->parent_id)->value('timezone');
        }

        return self::validZone($zone) ? (string) $zone : $this->branding->timezone();
    }

    /** Today's date on the site, Y-m-d. */
    public function todayOf(HrCompany $site): string
    {
        return CarbonImmutable::now($this->timezoneOf($site))->toDateString();
    }

    /**
     * The snapshot viewers of a site share for half a minute; a past day (Y-m-d on the site) is its record, kept longer.
     *
     * @return array<string, mixed>
     */
    public function cached(HrCompany $site, ?string $date = null): array
    {
        if ($date === null || $date >= $this->todayOf($site)) {
            return Cache::remember(self::cacheKey($site->id, null), self::FRESH_FOR, fn (): array => $this->snapshot($site));
        }

        return Cache::remember(self::cacheKey($site->id, $date), self::RECORD_FRESH_FOR, fn (): array => $this->snapshot($site, $date));
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(HrCompany $site, ?string $date = null): array
    {
        $zone = $this->timezoneOf($site);
        $live = $date === null;
        $now = $live ? CarbonImmutable::now($zone) : CarbonImmutable::parse($date.' 23:59:59', $zone);
        $day = $now->toDateString();
        $start = $now->startOfDay()->utc();
        $end = $now->startOfDay()->addDay()->utc();
        $nowMinute = $now->hour * 60 + $now->minute;

        $members = $this->floor->members($site);
        $rostered = $this->shifts->forPeople($members, CarbonImmutable::parse($day, 'UTC'), CarbonImmutable::parse($day, 'UTC'));
        $plan = $this->floor->forSite($site, $members);
        $departments = array_column($plan['departments'], 'name', 'id');
        $hours = $this->hours->hoursFor($site->id);
        $opens = self::minuteOf($hours['start']) ?? 540;
        $closes = self::minuteOf($hours['end']) ?? 1080;
        $lateAfter = $opens + (int) $hours['grace'];
        $countsLateness = $this->hours->countsLateness();
        $workingDay = $this->isWorkingDay($site, CarbonImmutable::parse($day));
        $ofSite = fn (Builder $query, string $column = 'user_id'): Builder => $query->whereIn($column, fn ($profiles) => $profiles
            ->select('user_id')->from('employee_profiles')->where('company_id', $site->id));

        $seatOf = [];
        foreach ($plan['items'] as $item) {
            if ($item['type'] === 'seat' && $item['user_id'] !== null) {
                $seatOf[$item['user_id']] = $item['id'];
            }
        }

        $scans = [];
        foreach ($ofSite(HrAttendanceDay::query())->whereDate('work_date', $day)->toBase()->get(['user_id', 'first_in', 'last_out']) as $row) {
            $in = self::minuteOf($row->first_in);
            $out = self::minuteOf($row->last_out);
            // A scan the site's clock has not reached yet has not happened yet.
            if ($live && $in !== null && $in > $nowMinute) {
                continue;
            }
            $scans[(int) $row->user_id] = ['in' => $in, 'out' => $live && $out !== null && $out > $nowMinute ? null : $out];
        }

        $leave = [];
        foreach ($ofSite(LeaveRequest::query())->where('status', LeaveStatus::Approved->value)
            ->whereDate('starts_on', '<=', $day)->whereDate('ends_on', '>=', $day)->toBase()->get(['user_id', 'half_day']) as $row) {
            $leave[(int) $row->user_id] = (bool) $row->half_day;
        }

        $trips = array_flip(array_map('intval', $ofSite(HrTravelRequest::query())
            ->whereIn('status', [HrTravelRequest::APPROVED, HrTravelRequest::BOOKED, HrTravelRequest::COMPLETED])
            ->whereDate('starts_on', '<=', $day)->whereDate('ends_on', '>=', $day)->toBase()->pluck('user_id')->all()));

        $thanks = [];
        foreach ($ofSite(HrThanks::query(), 'to_user_id')->whereNull('hidden_at')
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)->toBase()->get(['to_user_id', 'value']) as $row) {
            $thanks[(int) $row->to_user_id][] = (string) $row->value;
        }

        $looks = $ofSite(StaffProfile::query())->toBase()->get(['user_id', 'gender', 'avatar'])->keyBy('user_id');
        $today = CarbonImmutable::parse($day);
        $summary = array_fill_keys(['in', 'late', 'left', 'leave', 'trip', 'not_in', 'not_started', 'new', 'birthdays', 'anniversaries', 'thanked'], 0);
        $seatedRows = [];
        $unseatedRows = [];
        $unseated = 0;

        foreach ($members as $member) {
            /** @var User $member */
            $profile = $member->employeeProfile;
            $joined = $profile?->joined_on;
            $scan = $scans[$member->id] ?? null;
            $look = $looks->get($member->id);
            $years = $joined !== null && $joined->lessThanOrEqualTo($today) ? $today->year - $joined->year : 0;
            $hr = [
                'in' => $scan === null || $scan['in'] === null ? null : self::clock($scan['in']),
                'out' => $scan === null || $scan['out'] === null ? null : self::clock($scan['out']),
                'new' => $joined !== null && $joined->lessThanOrEqualTo($today) && $joined->diffInDays($today) < self::NEW_FOR_DAYS,
                'years' => $years > 0 && $joined->format('m-d') === $today->format('m-d') ? $years : null,
                // Only that it is the day: the year, and so the age, never leaves the employee file.
                'birthday' => $profile?->date_of_birth !== null && $profile->date_of_birth->format('m-d') === $today->format('m-d'),
                'thanks' => $thanks[$member->id] ?? [],
            ];
            $own = $rostered[$member->id][$day] ?? null;
            $ownWorking = $own !== null && $own->isRostered() ? ! $own->isOff() : $workingDay;
            $ownOpens = $own !== null && $own->kind === ShiftDay::SHIFT ? $own->startMinute() : $opens;
            $ownLateAfter = $own !== null && $own->kind === ShiftDay::SHIFT ? $ownOpens + $own->grace : $lateAfter;
            $late = $countsLateness && $ownWorking && $scan !== null && $scan['in'] !== null && $scan['in'] > $ownLateAfter;
            [$state, $label, $away] = $this->state($scan, $leave[$member->id] ?? null, isset($trips[$member->id]), $joined !== null && $joined->greaterThan($today), $ownWorking, $live, $nowMinute, $ownOpens);

            $bucket = match ($state) {
                'gone' => 'left',
                'in', 'leave', 'trip', 'not_started', 'not_in' => $state,
                default => null,
            };
            if ($bucket !== null) {
                $summary[$bucket]++;
            }
            $summary['late'] += $late ? 1 : 0;
            $summary['new'] += $hr['new'] ? 1 : 0;
            $summary['birthdays'] += $hr['birthday'] ? 1 : 0;
            $summary['anniversaries'] += $hr['years'] !== null ? 1 : 0;
            $summary['thanked'] += $hr['thanks'] !== [] ? 1 : 0;

            $row = [
                'id' => $member->id,
                'name' => (string) $member->name,
                'title' => (string) ($profile?->designation ?: $member->role?->label()),
                'department' => $departments[$member->department_id] ?? null,
                'gender' => $look?->gender ?: $profile?->gender,
                'avatar' => $look?->avatar,
                'seat_id' => $seatOf[$member->id] ?? null,
                'state' => $state,
                'state_label' => $label,
                'away' => $away,
                'started_late' => $late,
                'hr' => $hr,
            ];

            if ($row['seat_id'] !== null) {
                $seatedRows[] = $row;
            } else {
                $unseated++;
                if (count($unseatedRows) < self::UNSEATED_LISTED) {
                    $unseatedRows[] = $row;
                }
            }
        }

        return [
            'mode' => 'hr',
            'site' => ['id' => $site->id, 'name' => (string) $site->name],
            'generated_at' => CarbonImmutable::now($zone)->toIso8601String(),
            'date' => $day,
            'live' => $live,
            'working_day' => $workingDay,
            'timezone' => $zone,
            'now_minutes' => $live ? $nowMinute : $closes,
            'hours' => ['opens' => $opens, 'closes' => $closes, 'late_after' => $lateAfter, 'counts_lateness' => $countsLateness],
            'size' => $plan['size'],
            'items' => $plan['items'],
            'people' => [...$seatedRows, ...$unseatedRows],
            'summary' => $summary,
            'headcount' => $members->count(),
            'in_office' => $summary['in'],
            'unseated_total' => $unseated,
        ];
    }

    /**
     * What a person's day is now, with the words for it and, for an empty desk, why it is empty.
     *
     * @param  array{in: int|null, out: int|null}|null  $scan
     * @param  bool|null  $leave  Approved leave today: true for half a day, false for the whole day, null for none.
     * @return array{0: string, 1: string, 2: array{kind: string, label: string}|null}
     */
    private function state(?array $scan, ?bool $leave, bool $travelling, bool $notStarted, bool $workingDay, bool $live, int $nowMinute, int $opens): array
    {
        if ($notStarted) {
            return ['not_started', 'Has not started yet', ['kind' => 'off', 'label' => 'Has not started yet']];
        }

        if ($scan !== null && $scan['in'] !== null) {
            if ($scan['out'] !== null) {
                return ['gone', 'Left for the day at '.self::clock($scan['out']).', in at '.self::clock($scan['in']), null];
            }

            return ['in', ($live ? 'In since ' : 'In at ').self::clock($scan['in']).($leave === true ? ', on leave for half the day' : ''), null];
        }

        if ($leave !== null) {
            $label = $leave ? 'On leave for half the day' : 'On leave today';

            return ['leave', $label, ['kind' => 'leave', 'label' => $label]];
        }

        if ($travelling) {
            return ['trip', 'Travelling for work', ['kind' => 'trip', 'label' => 'Travelling for work']];
        }

        if (! $workingDay) {
            return ['off', 'Day off', null];
        }

        if ($live) {
            return ['not_in', $nowMinute < $opens ? 'Not in yet: the office opens at '.self::clock($opens) : 'Not in yet: no door scan today', null];
        }

        return ['not_in', 'No door scan that day', null];
    }

    /** Whether the day is in the site's working week and not one of its country's confirmed public holidays. */
    private function isWorkingDay(HrCompany $site, CarbonImmutable $day): bool
    {
        if (! in_array($day->dayOfWeekIso, self::WORKED[$site->work_pattern] ?? self::WORKED['mon_fri'], true)) {
            return false;
        }

        return ! HrHoliday::query()->where('country', $site->country)->where('status', HrHoliday::CONFIRMED)->whereDate('date', $day->toDateString())->exists();
    }

    /** Minutes after midnight of a "H:i" or "H:i:s" time; null for none. */
    private static function minuteOf(mixed $time): ?int
    {
        if (! is_string($time) || ! preg_match('/^(\d{1,2}):(\d{2})/', $time, $match)) {
            return null;
        }

        return (int) $match[1] * 60 + (int) $match[2];
    }

    private static function clock(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60) % 24, $minutes % 60);
    }

    private static function validZone(mixed $zone): bool
    {
        return is_string($zone) && $zone !== '' && in_array($zone, timezone_identifiers_list(), true);
    }
}
