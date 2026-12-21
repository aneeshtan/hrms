<?php

namespace App\Hr\People;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Models\EmployeeDependant;
use App\Models\EmployeeDocument;
use App\Models\HrAttendanceDay;
use App\Models\HrRequest;
use App\Models\HrRequestReply;
use App\Models\LeaveAdjustment;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * A copy of the HR records kept about one person, for answering their request to see their data: their account and
 * employee file, dependants, leave, attendance, the list of their documents (not the files) and their HR requests.
 * HR for the whole group makes it; each export is written to the audit log, without its contents.
 *
 * What the person would not see in the app either is left out: HR's internal notes on a request, and the details of a
 * confidential request (the person reads those on their own Requests page). Bank details are included only when the
 * person exporting may see this person's pay. Pay itself is not part of this export.
 *
 * Erasure is deliberately not offered: what may be deleted, and when, depends on each country's retention rules.
 */
final class PersonDataExport
{
    /** Employee file fields left out: internal links and alert bookkeeping, not data about the person. */
    private const INTERNAL_FIELDS = ['id', 'user_id', 'company_id', 'grade_id', 'cost_centre_id', 'dotted_line_id', 'hr_partner_id', 'buddy_id', 'scanner_user_id', 'probation_alerted_on', 'exit_alerted_on', 'employee_no_sequence'];

    private const BANK_FIELDS = ['bank_name', 'bank_account', 'iban', 'bank_routing_code'];

    public function __construct(
        private readonly HrAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws AuthorizationException
     */
    public function export(User $person, User $actor): array
    {
        $this->access->authorizeGroup($actor);
        $this->access->authorizePerson($actor, $person);

        $person->loadMissing(['employeeProfile.company', 'employeeProfile.grade', 'reportsTo', 'department']);
        $withBank = $this->access->seesPayOf($actor, $person);
        $profile = $person->employeeProfile;
        $file = $profile === null ? null : array_diff_key($profile->attributesToArray(), array_flip([...self::INTERNAL_FIELDS, ...($withBank ? [] : self::BANK_FIELDS)]));

        $data = [
            'exported_at' => now()->toIso8601String(),
            'exported_by' => $actor->name,
            'notes' => array_values(array_filter([
                'Documents are listed, not attached. Their files can be downloaded from the person\'s employee file.',
                'HR\'s internal notes on requests, and the details of confidential requests, are not included.',
                $withBank ? null : 'Bank details are not included: the person who made this export does not see this person\'s pay.',
                'Pay is not included.',
            ])),
            'account' => [
                'name' => $person->name,
                'email' => $person->email,
                'role' => $person->role?->label(),
                'department' => $person->department?->name,
                'manager' => $person->reportsTo?->name,
                'active' => (bool) $person->is_active,
                'created_at' => $person->created_at?->toIso8601String(),
            ],
            'employee_file' => $file === null ? null : $file + [
                'company' => $profile->company?->name,
                'grade' => $profile->grade?->code,
            ],
            'dependants' => EmployeeDependant::query()->where('user_id', $person->id)->orderBy('id')->get()
                ->map(fn (EmployeeDependant $dependant): array => [
                    'name' => $dependant->name,
                    'relation' => $dependant->relation,
                    'date_of_birth' => $dependant->date_of_birth?->toDateString(),
                    'nominee' => (bool) $dependant->is_nominee,
                ])->all(),
            'leave_requests' => LeaveRequest::query()->where('user_id', $person->id)->orderBy('starts_on')->orderBy('id')->get()
                ->map(fn (LeaveRequest $leave): array => [
                    'type' => $leave->type->label(),
                    'starts_on' => $leave->starts_on->toDateString(),
                    'ends_on' => $leave->ends_on->toDateString(),
                    'half_day' => (bool) $leave->half_day,
                    'days' => $leave->days,
                    'reason' => $leave->reason,
                    'status' => $leave->status->label(),
                    'decided_at' => $leave->decided_at?->toIso8601String(),
                    'decision_note' => $leave->decision_note,
                    'has_attachment' => $leave->document_id !== null,
                ])->all(),
            'leave_adjustments' => LeaveAdjustment::query()->where('user_id', $person->id)->orderBy('year')->orderBy('id')->get()
                ->map(fn (LeaveAdjustment $adjustment): array => [
                    'year' => $adjustment->year,
                    'type' => $adjustment->type->label(),
                    'kind' => $adjustment->kind,
                    'days' => $adjustment->days,
                    'note' => $adjustment->note,
                    'status' => $adjustment->status,
                ])->all(),
            'attendance' => HrAttendanceDay::query()->where('user_id', $person->id)->orderBy('work_date')->get()
                ->map(fn (HrAttendanceDay $day): array => [
                    'date' => $day->work_date->toDateString(),
                    'first_in' => $day->first_in,
                    'last_out' => $day->last_out,
                    'regular_minutes' => $day->regular_minutes,
                    'overtime_minutes' => $day->overtime_minutes,
                    'source' => $day->source,
                ])->all(),
            'documents' => EmployeeDocument::query()->where('user_id', $person->id)->orderBy('id')->get()
                ->map(fn (EmployeeDocument $document): array => [
                    'kind' => $document->kind->label(),
                    'number' => $document->number,
                    'expires_on' => $document->expires_on?->toDateString(),
                    'has_file' => $document->document_id !== null,
                ])->all(),
            'requests' => HrRequest::query()->where('user_id', $person->id)->with(['replies' => fn ($replies) => $replies->where('internal', false)->with('author:id,name')->orderBy('id')])->orderBy('id')->get()
                ->map(fn (HrRequest $request): array => [
                    'reference' => $request->reference(),
                    'category' => $request->category_label,
                    'subject' => $request->subject,
                    'details' => $request->confidential ? null : $request->details,
                    'confidential' => (bool) $request->confidential,
                    'status' => $request->statusLabel(),
                    'created_at' => $request->created_at?->toIso8601String(),
                    'resolved_at' => $request->resolved_at?->toIso8601String(),
                    'replies' => $request->confidential ? [] : $request->replies->map(fn (HrRequestReply $reply): array => [
                        'from' => $reply->author?->name,
                        'at' => $reply->created_at?->toIso8601String(),
                        'body' => $reply->body,
                    ])->all(),
                ])->all(),
        ];

        $this->audit->record('hr_person_data_exported', $actor, 'user', $person->id, context: [
            'sections' => ['account', 'employee_file', 'dependants', 'leave_requests', 'leave_adjustments', 'attendance', 'documents', 'requests'],
            'bank_details' => $withBank,
        ]);

        return $data;
    }
}
