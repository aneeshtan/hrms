<?php

namespace App\Hr\Reports\Builder\Datasets;

use App\Hr\Attendance\AttendanceBook;
use App\Hr\Attendance\DayStatus;
use App\Hr\Reports\Builder\Audience;
use App\Hr\Reports\Builder\Column;
use App\Hr\Reports\Builder\Dataset;
use App\Hr\Reports\Builder\ReportDefinition;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One row per person and working day over a run of at most two months: the status the attendance page shows (present,
 * late, absent, on leave …) with the first and last punch. Statuses are worked out by AttendanceBook, for a chunk of
 * people at a time; weekends, holidays, days still to come and days outside someone's employment are left out.
 */
final class AttendanceDaysDataset extends Dataset
{
    /** Statuses that are not a working day of the person, and so never a row. */
    private const SKIPPED = [DayStatus::OFF, DayStatus::UPCOMING, DayStatus::NOT_EMPLOYED];

    public function key(): string
    {
        return 'attendance_days';
    }

    public function label(): string
    {
        return 'Attendance days';
    }

    public function description(): string
    {
        return 'One row per person and working day (up to two months): present, late, absent, on leave, with punches.';
    }

    public function columns(Audience $audience): array
    {
        return $this->personColumns() + self::keyed([
            new Column('work_date', 'Date', Column::DATE, null, width: 12),
            new Column('attendance_status', 'Status', Column::ENUM, null, options: self::statuses(), width: 18),
            new Column('first_in', 'First in', Column::TEXT, null, width: 9),
            new Column('last_out', 'Last out', Column::TEXT, null, width: 9),
            new Column('late', 'Late', Column::BOOL, null, width: 7),
            new Column('absent', 'Absent, not explained', Column::BOOL, null, width: 9),
            new Column('overtime_minutes', 'Overtime minutes claimed', Column::NUMBER, null, width: 10),
        ]);
    }

    public function query(Audience $audience, ReportDefinition $definition): Builder
    {
        [$from, $to] = $definition->days($audience->today, $this->maxDays());

        return $this->withPerson(DB::table('users as person'), 'person.id')
            ->where(fn (Builder $people) => $people->whereNull('ep.joined_on')->orWhere('ep.joined_on', '<=', $to->toDateString()))
            ->where(fn (Builder $people) => $people->whereNull('ep.left_on')->orWhere('ep.left_on', '>=', $from->toDateString()))
            ->where(fn (Builder $people) => $people->whereNotNull('ep.joined_on')->orWhere('u.is_active', true));
    }

    public function idExpression(): string
    {
        return 'u.id';
    }

    public function defaultColumns(): array
    {
        return ['name', 'company', 'work_date', 'attendance_status', 'first_in', 'last_out'];
    }

    public function dateColumn(): ?string
    {
        return 'work_date';
    }

    public function statusColumn(): ?string
    {
        return 'attendance_status';
    }

    public function isGenerated(): bool
    {
        return true;
    }

    public function maxDays(): ?int
    {
        return 62;
    }

    public function derive(array $rows, array $keys, Audience $audience, ReportDefinition $definition): array
    {
        [$from, $to] = $definition->days($audience->today, $this->maxDays());
        $people = User::query()->whereIn('id', array_map(fn (array $row): int => (int) $row['_uid'], $rows))->with('employeeProfile.grade')->get();
        $grid = app(AttendanceBook::class)->grid($people, $from, $to);
        $expanded = [];

        foreach ($rows as $row) {
            foreach ($grid[(int) $row['_uid']] ?? [] as $date => $day) {
                if (in_array($day->status, self::SKIPPED, true)) {
                    continue;
                }

                $expanded[] = $row + [
                    'work_date' => $date,
                    'attendance_status' => $day->status,
                    'first_in' => $day->firstIn === null ? null : substr($day->firstIn, 0, 5),
                    'last_out' => $day->lastOut === null ? null : substr($day->lastOut, 0, 5),
                    'late' => $day->status === DayStatus::LATE,
                    'absent' => $day->status === DayStatus::ABSENT,
                    'overtime_minutes' => $day->overtimeClaimed,
                ];
            }
        }

        return $expanded;
    }

    /** @return array<string, string> */
    public static function statuses(): array
    {
        return array_map(fn (array $status): string => $status['label'], DayStatus::STATUSES);
    }
}
