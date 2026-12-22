<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * A notice from the HR Centre page in a person's bell: leave asked for or decided, a staff document about to expire,
 * a probation about to end. It lands in the bell; once it has, App\Hr\Notices\HrNoticeMail also emails it when HR has
 * turned email notices on and the person has not turned their own off.
 */
class HrNotice extends Notification
{
    public const LEAVE_REQUESTED = 'leave_requested';

    public const LEAVE_DECIDED = 'leave_decided';

    public const LEAVE_ON_BEHALF = 'leave_on_behalf';

    public const DOCUMENT_EXPIRING = 'staff_document_expiring';

    public const DOCUMENT_SUBMITTED = 'staff_document_submitted';

    public const DOCUMENT_DECIDED = 'staff_document_decided';

    public const PROBATION_ENDING = 'probation_ending';

    public const PROBATION_REVIEW = 'hr_probation_review';

    public const PROBATION_RECOMMENDED = 'hr_probation_recommended';

    public const PROBATION_DECIDED = 'hr_probation_decided';

    public const TASK_ASSIGNED = 'hr_task_assigned';

    public const EXIT_DUE = 'staff_exit_due';

    public const BUDDY_NAMED = 'buddy_named';

    public const LETTER_REQUESTED = 'hr_letter_requested';

    public const LETTER_DECIDED = 'hr_letter_decided';

    public const POLICY_TO_SIGN = 'hr_policy_to_sign';

    public const POLICY_PACK = 'hr_policy_pack';

    public const SURVEY_WAITING = 'hr_survey_waiting';

    public const THANKED = 'hr_thanked';

    public const ANNOUNCEMENT = 'hr_announcement';

    public const REQUEST_RAISED = 'hr_request_raised';

    public const REQUEST_REPLY = 'hr_request_reply';

    public const REQUEST_RESOLVED = 'hr_request_resolved';

    public const REQUEST_LATE = 'hr_request_late';

    public const MOVEMENT_WAITING = 'hr_movement_waiting';

    public const MOVEMENT_APPLIED = 'hr_movement_applied';

    public const CHANGE_REQUESTED = 'hr_change_requested';

    public const CHANGE_DECIDED = 'hr_change_decided';

    public const COMP_OFF_REQUESTED = 'hr_comp_off_requested';

    public const COMP_OFF_DECIDED = 'hr_comp_off_decided';

    public const RESIGNATION_SUBMITTED = 'hr_resignation_submitted';

    public const RESIGNATION_DECIDED = 'hr_resignation_decided';

    public const EXIT_APPROVAL = 'hr_exit_approval';

    public const EXIT_ACCOUNT_DISABLED = 'hr_exit_account_disabled';

    public const REPORT_READY = 'hr_report_ready';

    public const REQUISITION_WAITING = 'hr_requisition_waiting';

    public const REQUISITION_DECIDED = 'hr_requisition_decided';

    public const INTERVIEW_ASSIGNED = 'hr_interview_assigned';

    public const APPRAISAL_PHASE = 'hr_appraisal_phase';

    public const APPRAISAL_STEP = 'hr_appraisal_step';

    public const APPRAISAL_REMINDER = 'hr_appraisal_reminder';

    public const PIP_STARTED = 'hr_pip_started';

    public const COMP_REVIEW_OPEN = 'hr_comp_review_open';

    public const REWARDS_APPROVAL = 'hr_rewards_approval';

    public const REWARD_LETTER_ISSUED = 'hr_reward_letter_issued';

    public const PAYROLL_CHECK = 'hr_payroll_check';

    public const PAYSLIP_READY = 'hr_payslip_ready';

    public const LOAN_DECIDED = 'hr_loan_decided';

    public const COURSE_ASSIGNED = 'hr_course_assigned';

    public const COURSE_OVERDUE = 'hr_course_overdue';

    public const ATTENDANCE_EXPLAIN_REQUESTED = 'hr_attendance_explain_requested';

    public const ATTENDANCE_EXPLAIN_DECIDED = 'hr_attendance_explain_decided';

    public const ATTENDANCE_DIGEST = 'hr_attendance_digest';

    public const TRAVEL_WAITING = 'hr_travel_waiting';

    public const TRAVEL_DECIDED = 'hr_travel_decided';

    public const TRAVEL_BOOKED = 'hr_travel_booked';

    /** Someone was named to decide for an approver while they are away, or no longer is. */
    public const APPROVAL_DELEGATED = 'hr_approval_delegated';

    /** Something has waited at a manager step for the working days HR set: a reminder to decide it. */
    public const APPROVAL_REMINDER = 'hr_approval_reminder';

    /** Something waited too long at a manager step and was escalated: it now waits for the escalation target too. */
    public const APPROVAL_ESCALATED = 'hr_approval_escalated';

    public const ROSTER_PUBLISHED = 'hr_roster_published';

    public const ENCASHMENT_DECIDED = 'hr_encashment_decided';

    /** A transfer between linked installs waits for a second person at the sender, or for a decision at the receiver. */
    public const LINK_TRANSFER_WAITING = 'hr_link_transfer_waiting';

    /** A transfer sent to a linked install was accepted or declined there. */
    public const LINK_TRANSFER_DECIDED = 'hr_link_transfer_decided';

    /** Someone asked to switch pay sharing on for a linked install; a second person approves. */
    public const LINK_PAY_APPROVAL = 'hr_link_pay_approval';

    /** The head office replaced a link's secret: group HR and administrators at the subsidiary check it was meant. */
    public const LINK_SECRET_ROTATED = 'hr_link_secret_rotated';

    public function __construct(
        public readonly string $kind,
        public readonly string $title,
        public readonly string $body,
        public readonly string $url,
        /** Set on the copy sent to whoever covers for this person during their leave (App\Hr\Approvals\LeaveCover). */
        public readonly ?int $coverFor = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array{kind: string, title: string, body: string, url: string} */
    public function toArray(object $notifiable): array
    {
        return ['kind' => $this->kind, 'title' => $this->title, 'body' => $this->body, 'url' => $this->url];
    }
}
