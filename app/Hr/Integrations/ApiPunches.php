<?php

namespace App\Hr\Integrations;

use App\Audit\AuditLogger;
use App\Hr\Access\Scope;
use App\Hr\LeaveDesk;
use App\Models\EmployeeProfile;
use App\Models\HrApiClient;
use App\Models\HrApiPunch;
use App\Models\HrAttendanceDay;
use App\Models\User;
use App\Team\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Clock-in and clock-out punches an API client sends (a time clock, an access system). Each punch names the person by
 * their id or employee number, the moment with its time zone, and in or out. The client's own id for the punch makes
 * sending it again harmless: a punch already received is counted as a duplicate and changes nothing.
 *
 * A punch is kept as the time where the person's company is, and fills their attendance day: the first punch is the
 * In time and the last "out" punch the Out time. A day the door scanner already reported keeps the scanner's figures;
 * a punch only fills an In or Out time the scanner left empty. A day made from punches alone counts its minutes from
 * In to Out, all as regular time, and a later scanner file for that person and day replaces it. A person outside the
 * client's data limit is answered exactly as one who does not exist.
 */
final class ApiPunches
{
    public const MAX_PER_REQUEST = 500;

    /** The day source of a day made from API punches. */
    public const SOURCE = 'punch';

    /** How far back a punch may be, and how far ahead of the clock (a device's clock may run a little fast). */
    public const MAX_AGE_DAYS = 62;

    public const MAX_AHEAD_MINUTES = 10;

    public function __construct(
        private readonly LeaveDesk $desk,
        private readonly WebhookEvents $events,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<array{external_id: string, person_id?: int|null, employee_no?: string|null, at: string, direction: string}>  $punches
     *                                                                                                                                     Already checked for shape.
     * @return array{accepted: int, duplicates: int, rejected: list<array{index: int, external_id: string, reason: string}>}
     */
    public function record(HrApiClient $client, Scope $scope, array $punches): array
    {
        $people = $this->people($scope, $punches);
        $known = HrApiPunch::query()->where('client_id', $client->id)
            ->whereIn('external_id', array_column($punches, 'external_id'))->pluck('external_id')->flip();
        $result = ['accepted' => 0, 'duplicates' => 0, 'rejected' => []];
        $touched = [];
        $now = CarbonImmutable::now();

        foreach ($punches as $index => $punch) {
            $externalId = $punch['external_id'];

            if ($known->has($externalId)) {
                $result['duplicates']++;

                continue;
            }

            $person = isset($punch['person_id']) ? $people['by_id'][(int) $punch['person_id']] ?? null : $people['by_number'][(string) ($punch['employee_no'] ?? '')] ?? null;

            if (! $person instanceof User) {
                $result['rejected'][] = ['index' => $index, 'external_id' => $externalId, 'reason' => 'No such person.'];

                continue;
            }

            $at = CarbonImmutable::parse($punch['at']);

            if ($at->greaterThan($now->addMinutes(self::MAX_AHEAD_MINUTES)) || $at->lessThan($now->subDays(self::MAX_AGE_DAYS))) {
                $result['rejected'][] = ['index' => $index, 'external_id' => $externalId, 'reason' => 'The time is in the future or more than '.self::MAX_AGE_DAYS.' days ago.'];

                continue;
            }

            $local = $at->setTimezone($this->desk->timezoneFor($person));

            try {
                HrApiPunch::query()->create([
                    'client_id' => $client->id,
                    'external_id' => $externalId,
                    'user_id' => $person->id,
                    'punched_at' => $at->utc(),
                    'work_date' => $local->toDateString(),
                    'local_time' => $local->format('H:i:s'),
                    'direction' => $punch['direction'],
                ]);
            } catch (UniqueConstraintViolationException) {
                $result['duplicates']++;

                continue;
            }

            $known->put($externalId, true);
            $touched[$person->id.'|'.$local->toDateString()] = [$person, $local->toDateString()];
            $result['accepted']++;
        }

        foreach ($touched as [$person, $date]) {
            $this->fillDay($person, $date);
        }

        if ($result['accepted'] > 0) {
            $this->audit->record('hr_api_punches_received', null, 'hr_api_client', $client->id, null, [
                'accepted' => $result['accepted'],
                'duplicates' => $result['duplicates'],
                'rejected' => count($result['rejected']),
                'days' => count($touched),
            ]);
            $this->events->fire(WebhookEvents::ATTENDANCE_IMPORTED, [
                'import_id' => null,
                'source' => 'api_punches',
                'rows_read' => count($punches),
                'created' => $result['accepted'],
                'updated' => 0,
                'unchanged' => $result['duplicates'],
                'rejected' => count($result['rejected']),
            ], toEveryLimit: true);
        }

        return $result;
    }

    /** Fills one person's day from every punch received for it. */
    private function fillDay(User $person, string $date): void
    {
        DB::transaction(function () use ($person, $date): void {
            $punches = HrApiPunch::query()->where('user_id', $person->id)->whereDate('work_date', $date)->orderBy('local_time')->get(['local_time', 'direction']);

            if ($punches->isEmpty()) {
                return;
            }

            $firstIn = self::time($punches->first()->local_time);
            $outs = $punches->where('direction', HrApiPunch::OUT);
            $lastOut = $outs->isEmpty() ? null : self::time($outs->last()->local_time);

            if ($lastOut !== null && $lastOut <= $firstIn) {
                $lastOut = null;
            }

            $day = HrAttendanceDay::query()->where('user_id', $person->id)->whereDate('work_date', $date)->lockForUpdate()->first();

            if ($day !== null && $day->source !== self::SOURCE) {
                $day->update(array_filter([
                    'first_in' => $day->first_in === null ? $firstIn : null,
                    'last_out' => $day->last_out === null ? $lastOut : null,
                ]));

                return;
            }

            $minutes = $lastOut === null ? 0 : intdiv(strtotime('1970-01-01 '.$lastOut.' UTC') - strtotime('1970-01-01 '.$firstIn.' UTC'), 60);
            $values = [
                'first_in' => $firstIn,
                'last_out' => $lastOut,
                'regular_minutes' => $minutes,
                'overtime_minutes' => 0,
                'total_minutes' => $minutes,
                'imported_at' => now(),
            ];

            if ($day !== null) {
                $day->update($values);

                return;
            }

            $scannerId = EmployeeProfile::query()->where('user_id', $person->id)->value('scanner_user_id');
            HrAttendanceDay::query()->create($values + [
                'user_id' => $person->id,
                'scanner_user_id' => $scannerId ?: 'api:'.$person->id,
                'work_date' => $date,
                'source' => self::SOURCE,
            ]);
        });
    }

    /**
     * The people the punches name, among those the client reaches: active staff, never a machine account.
     *
     * @param  list<array<string, mixed>>  $punches
     * @return array{by_id: array<int, User>, by_number: array<string, User>}
     */
    private function people(Scope $scope, array $punches): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (array $punch): ?int => isset($punch['person_id']) ? (int) $punch['person_id'] : null, $punches))));
        $numbers = array_values(array_unique(array_filter(array_map(fn (array $punch): ?string => isset($punch['employee_no']) ? (string) $punch['employee_no'] : null, $punches))));

        if ($ids === [] && $numbers === []) {
            return ['by_id' => [], 'by_number' => []];
        }

        $people = $scope->constrainUsers(Departments::staff(User::query()))
            ->where(fn ($query) => $query->whereIn('id', $ids)->orWhereIn('id', EmployeeProfile::query()->select('user_id')->whereIn('employee_no', $numbers ?: ['']))
            )
            ->with('employeeProfile:id,user_id,employee_no,company_id')
            ->get();

        $byNumber = [];

        foreach ($people as $person) {
            if ($person->employeeProfile?->employee_no !== null) {
                $byNumber[(string) $person->employeeProfile->employee_no] = $person;
            }
        }

        return ['by_id' => $people->whereIn('id', $ids)->keyBy('id')->all(), 'by_number' => $byNumber];
    }

    /** A time as the attendance day keeps it, HH:MM:SS. */
    private static function time(string $value): string
    {
        return substr($value, 0, 8);
    }
}
