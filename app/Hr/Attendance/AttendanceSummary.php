<?php

namespace App\Hr\Attendance;

use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * One person's attendance for a month, in the figures payroll needs. Days still to come count only towards the
 * working days. Approved overtime counts only for people paid overtime. Unpaid leave counts a whole day for unpaid
 * kinds and half a day for half-paid kinds, halved again for a half-day request, as payroll counts it.
 */
final class AttendanceSummary
{
    /**
     * @return array{working_days: int, present_days: float, unexplained_absence_days: float, late_days: int, overtime_hours_approved: float, unpaid_leave_days: float}
     */
    public static function forMonth(User $person, int $year, int $month): array
    {
        $person->loadMissing('employeeProfile.grade');
        $from = CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'UTC');
        $statuses = app(AttendanceBook::class)->grid(collect([$person]), $from, $from->endOfMonth()->startOfDay())[$person->id];

        return self::totals($statuses, app(AttendanceSettings::class)->overtimeEligible($person));
    }

    /**
     * @param  array<string, DayStatus>  $statuses  One person's days.
     * @return array{working_days: int, present_days: float, unexplained_absence_days: float, late_days: int, overtime_hours_approved: float, unpaid_leave_days: float}
     */
    public static function totals(array $statuses, bool $paidOvertime): array
    {
        $totals = ['working_days' => 0, 'present_days' => 0.0, 'unexplained_absence_days' => 0.0, 'late_days' => 0, 'overtime_hours_approved' => 0.0, 'unpaid_leave_days' => 0.0];
        $approvedMinutes = 0;

        foreach ($statuses as $day) {
            $approvedMinutes += $day->status === DayStatus::NOT_EMPLOYED ? 0 : ($day->overtimeApproved ?? 0);

            if (in_array($day->status, [DayStatus::OFF, DayStatus::NOT_EMPLOYED], true)) {
                continue;
            }

            $totals['working_days']++;
            $totals['present_days'] += $day->presentShare();
            $totals['unexplained_absence_days'] += $day->absentShare();
            $totals['late_days'] += $day->status === DayStatus::LATE ? 1 : 0;
            $totals['unpaid_leave_days'] += $day->unpaidLeaveShare();
        }

        $totals['overtime_hours_approved'] = $paidOvertime ? round($approvedMinutes / 60, 2) : 0.0;

        return $totals;
    }
}
