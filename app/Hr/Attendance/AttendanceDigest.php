<?php

namespace App\Hr\Attendance;

use App\Hr\HrAccess;
use App\Models\HrAttendanceDay;
use App\Models\HrAttendanceImport;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Team\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The daily attendance digest in the bell: for one day, how many people were absent with no explanation, arrived late
 * or have no punch-out. Each HR person gets one notice about the people they look after (everyone, for HR of the
 * whole group); each manager gets one about their direct reports when there is something to look at, unless their
 * HR notice already covers the whole team. Statuses are worked out a few hundred people at a time. Sent once per day: by the first import that brings that day's data, or by the
 * morning command as a backstop. The import that sent it records the day in `digest_for`.
 */
final class AttendanceDigest
{
    public function __construct(
        private readonly AttendanceBook $book,
        private readonly HrAccess $access,
        private readonly DoorStart $start,
    ) {}

    /**
     * Sends the digest for a day unless it was already sent, there is no scanner data for it or door attendance
     * does not count yet.
     *
     * @return int How many people were told.
     */
    public function sendFor(CarbonImmutable $date, ?HrAttendanceImport $import = null): int
    {
        $day = $date->toDateString();

        if (! $this->start->counts($day)) {
            return 0;
        }

        return DB::transaction(function () use ($date, $day, $import): int {
            $already = HrAttendanceImport::query()->whereDate('digest_for', $day)->lockForUpdate()->exists();

            if ($already || ! HrAttendanceDay::query()->whereDate('work_date', $day)->exists()) {
                return 0;
            }

            $import ??= HrAttendanceImport::query()->latest('id')->first();

            if ($import === null) {
                return 0;
            }

            $import->update(['digest_for' => $day]);

            $people = Departments::staff(User::query())->with('employeeProfile')->get();
            $statuses = [];

            foreach ($people->chunk(300) as $batch) {
                $statuses += $this->book->grid($batch->values(), $date, $date);
            }

            $counts = fn (Collection $group): array => [
                'absent' => $group->filter(fn (User $person): bool => $statuses[$person->id][$day]->status === DayStatus::ABSENT)->count(),
                'late' => $group->filter(fn (User $person): bool => $statuses[$person->id][$day]->status === DayStatus::LATE)->count(),
                'missing' => $group->filter(fn (User $person): bool => $statuses[$person->id][$day]->status === DayStatus::MISSING_OUT)->count(),
            ];
            $url = route('hr.attendance.index', ['date' => $day]);
            $told = 0;
            $hr = $this->access->hrPeople();

            foreach ($hr as $member) {
                $scope = $this->access->managed($member);
                $theirs = $scope->isAll() ? $people : $people->filter(fn (User $person): bool => $scope->covers($person));
                $member->notify($this->notice($date, $counts($theirs), $scope->isAll() ? 'everyone' : 'the people you look after', $url));
                $told++;
            }

            $hrById = $hr->keyBy('id');

            foreach ($people->groupBy('reports_to_id') as $managerId => $team) {
                $manager = $people->firstWhere('id', (int) $managerId);

                if ($manager === null) {
                    continue;
                }

                $asHr = $hrById->get($manager->id);

                if ($asHr !== null && $team->every(fn (User $person): bool => $this->access->managesPerson($asHr, $person))) {
                    continue;
                }

                $teamCounts = $counts($team);

                if (array_sum($teamCounts) > 0) {
                    $manager->notify($this->notice($date, $teamCounts, 'your team', $url));
                    $told++;
                }
            }

            return $told;
        });
    }

    /**
     * @param  array{absent: int, late: int, missing: int}  $counts
     */
    private function notice(CarbonImmutable $date, array $counts, string $who, string $url): HrNotice
    {
        $plural = fn (int $count, string $one, string $many): string => $count.' '.($count === 1 ? $one : $many);

        return new HrNotice(
            HrNotice::ATTENDANCE_DIGEST,
            'Attendance for '.$date->format('l j M').' ('.$who.')',
            array_sum($counts) === 0
                ? 'Nothing to look at: nobody absent without an explanation, late or missing a punch-out.'
                : $plural($counts['absent'], 'absence', 'absences').' not explained, '.$plural($counts['late'], 'late arrival', 'late arrivals')
                    .' and '.$plural($counts['missing'], 'missing punch-out', 'missing punch-outs').'.',
            $url,
        );
    }
}
