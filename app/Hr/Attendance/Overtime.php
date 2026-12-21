<?php

namespace App\Hr\Attendance;

use App\Audit\AuditLogger;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Models\HrAttendanceDay;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Overtime the scanner counted is only claimed. For people whose employment type or grade is paid overtime (set per
 * company on the Attendance page), their manager or HR approves some or all of it day by day; only approved minutes
 * reach payroll. Everyone else is shown "comp off instead" and asks for comp-off credit on HR Centre.
 */
final class Overtime
{
    /** How far back claimed overtime waits for a decision. */
    public const WAITING_DAYS = 62;

    public function __construct(
        private readonly AttendanceAccess $access,
        private readonly AttendanceSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    public function decide(HrAttendanceDay $day, User $actor, int $approvedMinutes): HrAttendanceDay
    {
        $person = $day->user;

        if ($person === null || ! $this->access->canDecide($actor, $person)) {
            throw new LeaveDenied('Only the person\'s manager or HR approves overtime, and never their own.');
        }

        $person->loadMissing('employeeProfile.grade');
        $this->settings->forget();

        if (! $this->settings->overtimeEligible($person)) {
            throw new LeaveDenied($person->name.' is not paid overtime: their time is given back as comp off instead.');
        }

        if ($approvedMinutes < 0 || $approvedMinutes > $day->overtime_minutes) {
            throw new LeaveDenied('Approve between 0 and the '.$day->overtime_minutes.' minutes the scanner counted.');
        }

        $before = ['overtime_minutes' => $day->overtime_minutes, 'overtime_approved_minutes' => $day->overtime_approved_minutes];
        $day->update(['overtime_approved_minutes' => $approvedMinutes, 'overtime_decided_by' => $actor->id, 'overtime_decided_at' => now()]);
        $this->audit->record('hr_attendance_overtime_decided', $actor, 'hr_attendance_day', $day->id, $before, [
            'user_id' => $person->id,
            'work_date' => $day->work_date->toDateString(),
            'overtime_minutes' => $day->overtime_minutes,
            'overtime_approved_minutes' => $approvedMinutes,
        ]);

        return $day;
    }

    /**
     * Claimed overtime waiting for this person's decision, for people paid overtime: their direct reports', and those
     * of the people they do HR for. Never their own.
     *
     * @return Collection<int, HrAttendanceDay>
     */
    public function waitingFor(User $viewer): Collection
    {
        return HrAttendanceDay::query()
            ->where('overtime_minutes', '>', 0)
            ->whereNull('overtime_decided_at')
            ->whereNotNull('user_id')
            ->where('user_id', '!=', $viewer->id)
            ->whereDate('work_date', '>=', LeaveDesk::today()->subDays(self::WAITING_DAYS)->toDateString())
            ->where(fn ($query) => $this->access->constrainDecidable($viewer, $query))
            ->with('user.employeeProfile.grade')
            ->orderBy('work_date')
            ->limit(200)
            ->get()
            ->filter(fn (HrAttendanceDay $day): bool => $day->user !== null && $this->settings->overtimeEligible($day->user))
            ->values();
    }
}
