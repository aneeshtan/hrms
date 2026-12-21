<?php

namespace App\Hr\Attendance;

use App\Hr\LeaveRules\LeaveCalendar;
use App\Hr\Shifts\ShiftDay;
use App\Hr\Shifts\ShiftFor;
use App\Models\HrAttendanceDay;
use App\Models\HrAttendanceImport;
use App\Models\HrClockPunch;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Puts the in and out times of one source (phone clock-in, an attendance file) into a person's attendance day, the
 * same day row the door scanner fills. The day's In is the earliest In any source saw and its Out the latest Out, read
 * along the person's shift that day (so 02:00 after a night shift is later than 22:00). The day lists every source
 * that contributed.
 *
 * The scanner's own minutes are never changed. A day no scanner reported counts its minutes from In to Out less the
 * shift's unpaid break; anything past the shift's expected hours is overtime claimed, and every minute worked on a day
 * off or a public holiday is. A day re-filled by an attendance file takes the file's times (a corrected file corrects
 * it); phone punches are then laid over it again. When the overtime of a day already decided changes, the decision
 * is cleared so the new claim is decided again.
 */
final class PunchDays
{
    public const SCANNER = 'scanner';

    public const MOBILE = 'mobile';

    public const IMPORT = 'import';

    /** Day sources whose minutes come from the scanner and are kept as they are. */
    private const SCANNER_SOURCES = [HrAttendanceImport::UPLOAD, HrAttendanceImport::API];

    public function __construct(
        private readonly ShiftFor $shifts,
        private readonly LeaveCalendar $calendar,
    ) {}

    /**
     * Lays one source's In and Out over the person's day. With $replace, a day this source made itself takes these
     * times as they are instead of the earliest and latest.
     *
     * @return 'created'|'updated'|'unchanged'
     */
    public function fill(User $person, string $date, string $source, ?string $in, ?string $out, bool $replace = false): string
    {
        $person->loadMissing('employeeProfile');
        $hours = $this->shifts->day($person, CarbonImmutable::parse($date, 'UTC'));
        $in = $in === null ? null : self::time($in);
        $out = $out === null ? null : self::time($out);

        if ($in !== null && $out !== null && $hours->position($out) <= $hours->position($in)) {
            $out = null;
        }

        return DB::transaction(function () use ($person, $date, $source, $in, $out, $replace, $hours): string {
            $day = HrAttendanceDay::query()->where('user_id', $person->id)->whereDate('work_date', $date)->lockForUpdate()->orderBy('id')->first();

            if ($day === null) {
                if ($in === null) {
                    return 'unchanged';
                }

                $scannerId = $person->employeeProfile?->scanner_user_id;
                HrAttendanceDay::query()->create([
                    'user_id' => $person->id,
                    'scanner_user_id' => filled($scannerId) ? $scannerId : 'app:'.$person->id,
                    'work_date' => $date,
                    'first_in' => $in,
                    'last_out' => $out,
                    'source' => $source,
                    'sources' => $source,
                    'imported_at' => now(),
                ] + $this->minutes($person, $date, $hours, $in, $out));

                return 'created';
            }

            $own = $replace && $day->source === $source;
            $firstIn = $own ? $in : self::earliest($hours, $day->first_in, $in);
            $lastOut = $own ? $out : self::latest($hours, $day->last_out, $out);
            $values = [
                'first_in' => $firstIn,
                'last_out' => $lastOut !== null && $firstIn !== null && $hours->position($lastOut) <= $hours->position($firstIn) ? null : $lastOut,
                'sources' => self::withSource($day->sources ?? self::sourceName($day->source), $source),
            ];

            if (! in_array($day->source, self::SCANNER_SOURCES, true)) {
                $values += $this->minutes($person, $date, $hours, $values['first_in'], $values['last_out']);
            }

            $changed = array_filter($values, fn (mixed $value, string $field): bool => $day->getAttribute($field) !== $value, ARRAY_FILTER_USE_BOTH);

            if ($changed === []) {
                return 'unchanged';
            }

            $reopen = array_key_exists('overtime_minutes', $changed) && ($day->overtime_decided_at !== null || $day->overtime_approved_minutes !== null);
            $day->update($changed + ['imported_at' => now()]
                + ($reopen ? ['overtime_approved_minutes' => null, 'overtime_decided_by' => null, 'overtime_decided_at' => null] : []));

            return 'updated';
        });
    }

    /** Lays the person's phone punches of a day over the day: the earliest punch is In, the latest "out" punch Out. */
    public function fromPhone(User $person, string $date): void
    {
        $punches = HrClockPunch::query()->where('user_id', $person->id)->whereDate('work_date', $date)->get(['local_time', 'direction']);

        if ($punches->isEmpty()) {
            return;
        }

        $person->loadMissing('employeeProfile');
        $hours = $this->shifts->day($person, CarbonImmutable::parse($date, 'UTC'));
        $sorted = $punches->sortBy(fn (HrClockPunch $punch): int => $hours->position($punch->local_time) * 60 + (int) substr($punch->local_time, 6, 2))->values();
        $outs = $sorted->where('direction', HrClockPunch::OUT);

        $this->fill($person, $date, self::MOBILE, $sorted->first()->local_time, $outs->isEmpty() ? null : $outs->last()->local_time);
    }

    /** What a day source is called in the list of sources. */
    public static function sourceName(?string $source): string
    {
        return match ($source) {
            HrAttendanceImport::UPLOAD, HrAttendanceImport::API, null => self::SCANNER,
            default => $source,
        };
    }

    /** Adds a source to a comma-separated list once. */
    public static function withSource(?string $list, string $source): string
    {
        $sources = array_values(array_filter(explode(',', (string) $list)));

        if (! in_array($source, $sources, true)) {
            $sources[] = $source;
        }

        return mb_substr(implode(',', $sources), 0, 60);
    }

    /**
     * Minutes worked, regular and overtime, from In to Out on the person's hours that day.
     *
     * @return array{regular_minutes: int, overtime_minutes: int, total_minutes: int}
     */
    private function minutes(User $person, string $date, ShiftDay $hours, ?string $in, ?string $out): array
    {
        if ($in === null || $out === null) {
            return ['regular_minutes' => 0, 'overtime_minutes' => 0, 'total_minutes' => 0];
        }

        $worked = max(0, $hours->position($out) - $hours->position($in) - $hours->breakMinutes);
        $day = CarbonImmutable::parse($date, 'UTC');
        $working = AttendanceBook::isWorkingDay($hours, $date, $this->calendar->daysOff($person, $day, $day));
        $overtime = $working ? max(0, $worked - $hours->expectedMinutes()) : $worked;

        return ['regular_minutes' => $worked - $overtime, 'overtime_minutes' => $overtime, 'total_minutes' => $worked];
    }

    private static function earliest(ShiftDay $hours, ?string $kept, ?string $new): ?string
    {
        if ($kept === null || $new === null) {
            return $kept === null ? $new : self::time($kept);
        }

        return $hours->position($new) < $hours->position($kept) || ($hours->position($new) === $hours->position($kept) && $new < self::time($kept)) ? $new : self::time($kept);
    }

    private static function latest(ShiftDay $hours, ?string $kept, ?string $new): ?string
    {
        if ($kept === null || $new === null) {
            return $kept === null ? $new : self::time($kept);
        }

        return $hours->position($new) > $hours->position($kept) || ($hours->position($new) === $hours->position($kept) && $new > self::time($kept)) ? $new : self::time($kept);
    }

    /** A time as the attendance day keeps it, HH:MM:SS. */
    private static function time(string $value): string
    {
        return strlen($value) === 5 ? $value.':00' : substr($value, 0, 8);
    }
}
