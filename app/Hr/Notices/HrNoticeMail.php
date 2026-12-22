<?php

namespace App\Hr\Notices;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Mail\StaffActionMail;
use App\Mail\StaffNotice;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Notifications\HrNoticeEmail;
use App\Settings\SettingsStore;
use Illuminate\Support\Facades\Gate;

/**
 * HR notices by email. Every HR notice lands in the person's bell; when HR for the group turns email on, the same
 * notice is also sent to the person's sign-in address as a staff notice (App\Mail\StaffActionMail, the only mail the
 * system lets out), with one button back to the page where they act. Off until HR turns it on. HR chooses between
 * the notices a person must act on or is told the outcome of, and every notice; each person may turn their own off.
 * The email goes out after the page has answered, and a mail server that fails never fails the HR action.
 */
final class HrNoticeMail
{
    public const OFF = 'off';

    public const ACTIONS = 'actions';

    public const ALL = 'all';

    public const MODES = [
        self::OFF => 'Off: the bell only',
        self::ACTIONS => 'Things to act on, and decisions on a person\'s own requests',
        self::ALL => 'Every HR notice',
    ];

    /** Something waits for this person. */
    private const WAITING = [
        HrNotice::LEAVE_REQUESTED, HrNotice::DOCUMENT_SUBMITTED, HrNotice::TASK_ASSIGNED, HrNotice::LETTER_REQUESTED,
        HrNotice::POLICY_TO_SIGN, HrNotice::POLICY_PACK, HrNotice::SURVEY_WAITING, HrNotice::REQUEST_RAISED, HrNotice::REQUEST_REPLY,
        HrNotice::REQUEST_LATE, HrNotice::MOVEMENT_WAITING, HrNotice::CHANGE_REQUESTED, HrNotice::COMP_OFF_REQUESTED,
        HrNotice::RESIGNATION_SUBMITTED, HrNotice::EXIT_APPROVAL, HrNotice::REQUISITION_WAITING, HrNotice::INTERVIEW_ASSIGNED,
        HrNotice::APPRAISAL_STEP, HrNotice::APPRAISAL_REMINDER, HrNotice::COMP_REVIEW_OPEN, HrNotice::REWARDS_APPROVAL,
        HrNotice::PAYROLL_CHECK, HrNotice::COURSE_ASSIGNED, HrNotice::COURSE_OVERDUE, HrNotice::ATTENDANCE_EXPLAIN_REQUESTED,
        HrNotice::TRAVEL_WAITING, HrNotice::DOCUMENT_EXPIRING, HrNotice::PROBATION_ENDING, HrNotice::EXIT_DUE,
        HrNotice::PROBATION_REVIEW, HrNotice::PROBATION_RECOMMENDED,
        HrNotice::APPROVAL_DELEGATED, HrNotice::APPROVAL_REMINDER, HrNotice::APPROVAL_ESCALATED,
        HrNotice::LINK_TRANSFER_WAITING, HrNotice::LINK_PAY_APPROVAL, HrNotice::LINK_SECRET_ROTATED,
    ];

    /** The outcome of something the person asked for, or a change to their own record. */
    private const OUTCOMES = [
        HrNotice::LEAVE_DECIDED, HrNotice::LEAVE_ON_BEHALF, HrNotice::DOCUMENT_DECIDED, HrNotice::LETTER_DECIDED,
        HrNotice::REQUEST_RESOLVED, HrNotice::MOVEMENT_APPLIED, HrNotice::CHANGE_DECIDED, HrNotice::COMP_OFF_DECIDED,
        HrNotice::RESIGNATION_DECIDED, HrNotice::REQUISITION_DECIDED, HrNotice::PIP_STARTED, HrNotice::REWARD_LETTER_ISSUED,
        HrNotice::ATTENDANCE_EXPLAIN_DECIDED, HrNotice::TRAVEL_DECIDED, HrNotice::TRAVEL_BOOKED, HrNotice::REPORT_READY,
        HrNotice::PAYSLIP_READY, HrNotice::LOAN_DECIDED,
        HrNotice::PROBATION_DECIDED,
        HrNotice::ROSTER_PUBLISHED, HrNotice::ENCASHMENT_DECIDED, HrNotice::LINK_TRANSFER_DECIDED,
    ];

    private const MODE_SETTING = 'hr.email_notices.mode';

    private const PERSON_SETTING = 'hr.email_notices.person.';

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly HrAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    /** What HR for the group has chosen to send by email. */
    public function mode(): string
    {
        $mode = $this->settings->get(self::MODE_SETTING, self::OFF);

        return is_string($mode) && isset(self::MODES[$mode]) ? $mode : self::OFF;
    }

    public function saveMode(string $mode, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($actor);

        $before = $this->mode();

        if (isset(self::MODES[$mode]) && $mode !== $before) {
            $this->settings->set(self::MODE_SETTING, $mode, $actor);
            $this->audit->record('hr_email_notices_changed', $actor, 'hr_email_notices', null, ['mode' => $before], ['mode' => $mode]);
        }
    }

    /** Whether this person has left their own emails on. On unless they turned them off. */
    public function personWants(User $person): bool
    {
        return $this->settings->get(self::PERSON_SETTING.$person->id, true) !== false;
    }

    public function savePersonWants(User $person, bool $wants): void
    {
        if ($wants !== $this->personWants($person)) {
            $this->settings->set(self::PERSON_SETTING.$person->id, $wants, $person);
        }
    }

    /** Whether a notice of this kind is emailed to this person as things stand. */
    public function sendsTo(User $person, string $kind): bool
    {
        $mode = $this->mode();

        return $mode !== self::OFF
            && $person->is_active
            && filter_var((string) $person->email, FILTER_VALIDATE_EMAIL) !== false
            && ($mode === self::ALL || in_array($kind, self::WAITING, true) || in_array($kind, self::OUTCOMES, true))
            && $this->personWants($person);
    }

    /** Emails the notice the person has just been given in their bell, when email is on for it. */
    public function deliver(User $person, HrNotice $notice): void
    {
        if ($this->sendsTo($person, $notice->kind)) {
            StaffActionMail::notify([$person], new HrNoticeEmail($this->compose($notice)));
        }
    }

    /** A message to the person's own address that says email works, sent whatever the mode. */
    public function sendTest(User $person): void
    {
        StaffActionMail::notify([$person], new HrNoticeEmail(new StaffNotice(
            subject: 'Test: HR notices by email',
            headline: 'HR notices reach this address',
            intro: 'You asked for a test message. HR notices sent by email arrive here, each with a button to the page where you act.',
            actionText: 'Open email notices',
            actionUrl: route('hr.notices.edit'),
            reason: 'You received this because you pressed "Send me a test" on the Email notices page.',
            tone: 'info',
        )));
    }

    public function compose(HrNotice $notice): StaffNotice
    {
        $waiting = in_array($notice->kind, self::WAITING, true);

        return new StaffNotice(
            subject: $notice->title,
            headline: $notice->title,
            intro: $notice->body !== '' ? $notice->body : 'Open the page for the details.',
            actionText: $waiting ? 'Open and act' : 'Open the details',
            actionUrl: $notice->url,
            reason: 'You received this because HR notices are sent by email. To stop them, open Email notices from your account menu: '.StaffNotice::absoluteUrl(route('hr.notices.edit', absolute: false)),
            tone: $waiting ? 'action' : 'info',
        );
    }
}
