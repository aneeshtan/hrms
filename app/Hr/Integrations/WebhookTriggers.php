<?php

namespace App\Hr\Integrations;

use App\Hr\LeaveStatus;
use App\Models\EmployeeMovement;
use App\Models\EmployeeProfile;
use App\Models\HrAttendanceImport;
use App\Models\HrPayrollRun;
use App\Models\LeaveRequest;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Where each HR event starts: listeners on the records the HR pages already save, so no HR action changes to send them.
 * A person is created with their account (a machine account is not a person); their job details change on the
 * account or the employee file; they leave when the file gets a leaving date. Leave is approved or cancelled when its
 * status turns so; a movement is applied when it takes effect; an attendance import is finished when its summary is
 * written; a payroll run is approved when someone other than its preparer checks it. A listener never throws.
 */
final class WebhookTriggers
{
    /** Account fields whose change is a person.updated. Sign-ins, passwords and the like are not. */
    public const ACCOUNT_FIELDS = ['name', 'email', 'role', 'is_active', 'department_id', 'reports_to_id'];

    /** Employee file fields whose change is a person.updated. Private details and pay are not sent, nor their change. */
    public const FILE_FIELDS = [
        'employee_no', 'company_id', 'designation', 'employment_type', 'grade_id', 'cost_centre_id', 'joined_on',
        'probation_ends_on', 'probation_outcome', 'work_email', 'dotted_line_id', 'hr_partner_id', 'left_on',
    ];

    public static function register(): void
    {
        User::created(self::guard(function (User $user): void {
            if ($user->role?->isMachine() ?? false) {
                return;
            }

            self::events()->fire(WebhookEvents::PERSON_CREATED, ['person_id' => $user->id], null, onceKey: (string) $user->id);
        }));

        User::updated(self::guard(function (User $user): void {
            $changed = array_values(array_intersect(self::ACCOUNT_FIELDS, array_keys($user->getChanges())));

            if ($changed === [] || ($user->role?->isMachine() ?? false)) {
                return;
            }

            $profile = EmployeeProfile::query()->where('user_id', $user->id)->first(['employee_no', 'company_id']);
            self::events()->fire(WebhookEvents::PERSON_UPDATED, [
                'person_id' => $user->id,
                'employee_no' => $profile?->employee_no,
                'company_id' => $profile?->company_id,
                'changed' => $changed,
            ], $profile?->company_id, onceKey: (string) $user->id);
        }));

        $profileSaved = function (EmployeeProfile $profile, bool $created): void {
            $changes = $created ? array_filter($profile->getAttributes(), fn (mixed $value): bool => $value !== null) : $profile->getChanges();
            $changed = array_values(array_intersect(self::FILE_FIELDS, array_keys($changes)));

            if ($changed === []) {
                return;
            }

            $companies = [$profile->company_id, $created ? null : $profile->getOriginal('company_id')];
            $left = in_array('left_on', $changed, true) && $profile->left_on !== null && ($created || $profile->getOriginal('left_on') === null);

            if ($left) {
                self::events()->fire(WebhookEvents::PERSON_LEFT, [
                    'person_id' => $profile->user_id,
                    'employee_no' => $profile->employee_no,
                    'company_id' => $profile->company_id,
                    'left_on' => $profile->left_on?->toDateString(),
                ], $companies, onceKey: (string) $profile->user_id);
            }

            $changed = array_values(array_diff($changed, $left ? ['left_on'] : []));

            if ($changed === []) {
                return;
            }

            self::events()->fire(WebhookEvents::PERSON_UPDATED, [
                'person_id' => $profile->user_id,
                'employee_no' => $profile->employee_no,
                'company_id' => $profile->company_id,
                'changed' => $changed,
            ], $companies, onceKey: (string) $profile->user_id);
        };
        EmployeeProfile::created(self::guard(fn (EmployeeProfile $profile) => $profileSaved($profile, true)));
        EmployeeProfile::updated(self::guard(fn (EmployeeProfile $profile) => $profileSaved($profile, false)));

        $leaveSaved = function (LeaveRequest $leave, bool $created): void {
            $event = match (true) {
                $leave->status === LeaveStatus::Approved && ($created || $leave->wasChanged('status')) => WebhookEvents::LEAVE_APPROVED,
                $leave->status === LeaveStatus::Cancelled && ! $created && $leave->wasChanged('status') => WebhookEvents::LEAVE_CANCELLED,
                default => null,
            };

            if ($event === null) {
                return;
            }

            $companyId = EmployeeProfile::query()->where('user_id', $leave->user_id)->value('company_id');
            self::events()->fire($event, [
                'leave_request_id' => $leave->id,
                'person_id' => $leave->user_id,
                'type' => $leave->type->value,
                'starts_on' => $leave->starts_on->toDateString(),
                'ends_on' => $leave->ends_on->toDateString(),
                'half_day' => (bool) $leave->half_day,
                'days' => (float) $leave->days,
            ], $companyId === null ? null : (int) $companyId, onceKey: (string) $leave->id);
        };
        LeaveRequest::created(self::guard(fn (LeaveRequest $leave) => $leaveSaved($leave, true)));
        LeaveRequest::updated(self::guard(fn (LeaveRequest $leave) => $leaveSaved($leave, false)));

        $movementSaved = function (EmployeeMovement $movement, bool $created): void {
            if ($movement->status !== EmployeeMovement::APPLIED || (! $created && ! $movement->wasChanged('status'))) {
                return;
            }

            $companyId = EmployeeProfile::query()->where('user_id', $movement->user_id)->value('company_id');
            $companies = [$companyId === null ? null : (int) $companyId];

            foreach (['from', 'to'] as $side) {
                $value = $movement->changes['company_id'][$side] ?? null;
                $companies[] = is_numeric($value) ? (int) $value : null;
            }

            self::events()->fire(WebhookEvents::MOVEMENT_APPLIED, [
                'movement_id' => $movement->id,
                'person_id' => $movement->user_id,
                'kind' => $movement->kind,
                'effective_on' => $movement->effective_on->toDateString(),
            ], array_values(array_filter($companies, fn (?int $id): bool => $id !== null)) ?: null, onceKey: (string) $movement->id);
        };
        EmployeeMovement::created(self::guard(fn (EmployeeMovement $movement) => $movementSaved($movement, true)));
        EmployeeMovement::updated(self::guard(fn (EmployeeMovement $movement) => $movementSaved($movement, false)));

        HrAttendanceImport::updated(self::guard(function (HrAttendanceImport $import): void {
            if (! $import->wasChanged('error_report')) {
                return;
            }

            self::events()->fire(WebhookEvents::ATTENDANCE_IMPORTED, [
                'import_id' => $import->id,
                'source' => $import->source,
                'rows_read' => (int) $import->rows_read,
                'created' => (int) $import->rows_created,
                'updated' => (int) $import->rows_updated,
                'unchanged' => (int) $import->rows_unchanged,
                'rejected' => (int) $import->rows_rejected,
            ], toEveryLimit: true, onceKey: 'import-'.$import->id);
        }));

        HrPayrollRun::updated(self::guard(function (HrPayrollRun $run): void {
            if ($run->status !== HrPayrollRun::CHECKED || ! $run->wasChanged('status')) {
                return;
            }

            self::events()->fire(WebhookEvents::PAYROLL_RUN_APPROVED, [
                'payroll_run_id' => $run->id,
                'company_id' => $run->company_id,
                'year' => $run->year,
                'month' => $run->month,
            ], $run->company_id, onceKey: (string) $run->id);
        }));
    }

    private static function events(): WebhookEvents
    {
        return app(WebhookEvents::class);
    }

    /**
     * Wraps a listener so nothing in it can stop the save that called it.
     *
     * @template TModel of Model
     *
     * @param  Closure(TModel): void  $listener
     * @return Closure(TModel): void
     */
    private static function guard(Closure $listener): Closure
    {
        return static function (Model $model) use ($listener): void {
            try {
                $listener($model);
            } catch (Throwable $exception) {
                report($exception);
            }
        };
    }
}
