<?php

namespace App\Hr\Attendance;

use App\Models\HrAttendanceExplanation;

/**
 * One person's attendance on one day, as we work it out: from the person's working week and holidays, their approved
 * leave, what the door scanner saw, the office hours and any explanation accepted for the day. The scanner's own
 * exception text is kept for reference but never decides the status on its own.
 */
final readonly class DayStatus
{
    public const OFF = 'off';

    public const LEAVE = 'leave';

    public const PRESENT = 'present';

    public const LATE = 'late';

    public const LEFT_EARLY = 'left_early';

    public const MISSING_OUT = 'missing_out';

    public const ABSENT = 'absent';

    public const EXPLAINED = 'explained';

    public const NOT_IN_YET = 'not_in_yet';

    public const NOT_LINKED = 'not_linked';

    public const NO_DATA = 'no_data';

    /** No punch on a day before door attendance counts (App\Hr\Attendance\DoorStart). */
    public const NOT_COUNTED = 'not_counted';

    public const NOT_EMPLOYED = 'not_employed';

    public const UPCOMING = 'upcoming';

    /** @var array<string, array{label: string, letter: string, pill: string}> */
    public const STATUSES = [
        self::PRESENT => ['label' => 'Present', 'letter' => 'P', 'pill' => 'pill-green'],
        self::LATE => ['label' => 'Late', 'letter' => 'T', 'pill' => 'pill-amber'],
        self::LEFT_EARLY => ['label' => 'Left early', 'letter' => 'D', 'pill' => 'pill-amber'],
        self::MISSING_OUT => ['label' => 'Missing punch-out', 'letter' => 'M', 'pill' => 'pill-amber'],
        self::ABSENT => ['label' => 'Absent, not explained', 'letter' => 'A', 'pill' => 'pill-red'],
        self::EXPLAINED => ['label' => 'Explained', 'letter' => 'E', 'pill' => 'pill-blue'],
        self::LEAVE => ['label' => 'On leave', 'letter' => 'L', 'pill' => 'pill-blue'],
        self::OFF => ['label' => 'Weekend or holiday', 'letter' => 'O', 'pill' => 'pill-gray'],
        self::NOT_IN_YET => ['label' => 'Not in yet', 'letter' => '·', 'pill' => 'pill-gray'],
        self::NOT_LINKED => ['label' => 'No scanner ID', 'letter' => '?', 'pill' => 'pill-gray'],
        self::NO_DATA => ['label' => 'No scanner data', 'letter' => '', 'pill' => 'pill-gray'],
        self::NOT_COUNTED => ['label' => 'No punch, not counted', 'letter' => 'N', 'pill' => 'pill-gray'],
        self::NOT_EMPLOYED => ['label' => 'Not employed', 'letter' => '-', 'pill' => 'pill-gray'],
        self::UPCOMING => ['label' => 'Still to come', 'letter' => '', 'pill' => 'pill-gray'],
    ];

    /** The statuses a person may explain. */
    public const EXPLAINABLE = [self::ABSENT, self::LATE, self::LEFT_EARLY, self::MISSING_OUT];

    /**
     * @param  string|null  $original  For an explained day, the status before the explanation was accepted.
     * @param  'full'|'half'|'unpaid'|null  $leavePaid  For a day of leave, how its kind of leave is paid.
     * @param  string|null  $shiftLabel  The rostered shift or day off, when the roster sets the day.
     */
    public function __construct(
        public string $date,
        public string $status,
        public ?string $firstIn = null,
        public ?string $lastOut = null,
        public bool $halfDayLeave = false,
        public ?string $leaveLabel = null,
        public ?string $leavePaid = null,
        public ?string $original = null,
        public ?int $dayId = null,
        public int $overtimeClaimed = 0,
        public ?int $overtimeApproved = null,
        public ?string $scannerExceptions = null,
        public ?HrAttendanceExplanation $explanation = null,
        public ?string $shiftLabel = null,
    ) {}

    public function label(): string
    {
        $label = self::STATUSES[$this->status]['label'];

        if ($this->status === self::LEAVE) {
            return ($this->leaveLabel ?? 'On leave').($this->halfDayLeave ? ', half day' : '');
        }

        if ($this->status === self::EXPLAINED && $this->original !== null) {
            return 'Explained (was '.lcfirst(self::STATUSES[$this->original]['label']).')';
        }

        return $label;
    }

    public function letter(): string
    {
        return $this->status === self::LEAVE && $this->halfDayLeave ? 'H' : self::STATUSES[$this->status]['letter'];
    }

    public function pill(): string
    {
        return self::STATUSES[$this->status]['pill'];
    }

    public function explainable(): bool
    {
        return in_array($this->status, self::EXPLAINABLE, true);
    }

    /** Whether the person was at work: present, late, left early, missing a punch-out, or explained. */
    public function attended(): bool
    {
        return in_array($this->status, [self::PRESENT, self::LATE, self::LEFT_EARLY, self::MISSING_OUT, self::EXPLAINED], true)
            || ($this->status === self::LEAVE && $this->halfDayLeave && $this->firstIn !== null);
    }

    /** The share of a day counted as present: a whole day, or half beside half a day of leave. */
    public function presentShare(): float
    {
        if ($this->status === self::LEAVE) {
            return $this->halfDayLeave && $this->firstIn !== null ? 0.5 : 0.0;
        }

        return $this->attended() ? 1.0 : 0.0;
    }

    /** The share of a day counted as absent with no explanation: a whole day, or half beside half a day of leave. */
    public function absentShare(): float
    {
        if ($this->status === self::ABSENT) {
            return 1.0;
        }

        return $this->status === self::LEAVE && $this->halfDayLeave && $this->firstIn === null && $this->original === self::ABSENT ? 0.5 : 0.0;
    }

    /**
     * The share of a day of leave that is unpaid: a whole day of unpaid leave, half a day of half-paid leave, and half
     * of each for a half-day request. Matches App\Hr\Payroll\PayrollRuns::unpaidLeave.
     */
    public function unpaidLeaveShare(): float
    {
        if ($this->status !== self::LEAVE) {
            return 0.0;
        }

        $share = match ($this->leavePaid) {
            'unpaid' => 1.0,
            'half' => 0.5,
            default => 0.0,
        };

        return $this->halfDayLeave ? $share / 2 : $share;
    }

    /** "08:03 – 17:40", "08:03 – no punch-out" or "—". */
    public function times(): string
    {
        if ($this->firstIn === null) {
            return '—';
        }

        return substr($this->firstIn, 0, 5).' – '.($this->lastOut === null ? 'no punch-out' : substr($this->lastOut, 0, 5));
    }
}
