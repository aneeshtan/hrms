<?php

namespace App\Hr\Shifts;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Models\HrCompany;
use App\Models\HrShift;
use App\Models\User;

/**
 * The shifts HR defines for a company or branch: a name, a start and an end (an end at or before the start is the
 * next day), the unpaid break, the grace before someone is late, and a colour from a fixed set. A shift in use is
 * switched off rather than removed, so past rosters still read. Only HR who look after the company keeps them.
 */
final class Shifts
{
    public function __construct(
        private readonly HrAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{name: string, starts_at: string, ends_at: string, break_minutes?: int|string|null, grace_minutes?: int|string|null, colour?: string|null, is_active?: bool}  $input
     */
    public function save(HrCompany $company, array $input, User $actor, ?HrShift $shift = null): HrShift
    {
        $this->access->authorizeCompany($actor, $company);

        if ($shift !== null && $shift->company_id !== $company->id) {
            throw new LeaveDenied('That shift belongs to another company.');
        }

        $name = trim($input['name']);
        $start = trim($input['starts_at']);
        $end = trim($input['ends_at']);

        foreach ([$start, $end] as $time) {
            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
                throw new LeaveDenied('Write shift times as HH:MM, for example 07:00 and 15:00.');
            }
        }

        if ($start === $end) {
            throw new LeaveDenied('A shift ends at another time than it starts.');
        }

        $break = (int) ($input['break_minutes'] ?? 0);
        $grace = (int) ($input['grace_minutes'] ?? 0);
        $length = (ShiftDay::minuteOf($end) - ShiftDay::minuteOf($start) + 1440) % 1440;

        if ($break < 0 || $break >= $length) {
            throw new LeaveDenied('The break is shorter than the shift.');
        }

        if ($grace < 0 || $grace > 180) {
            throw new LeaveDenied('Grace is between 0 and 180 minutes.');
        }

        $colour = array_key_exists((string) ($input['colour'] ?? ''), HrShift::COLOURS) ? (string) $input['colour'] : 'blue';
        $before = $shift?->only(['name', 'starts_at', 'ends_at', 'break_minutes', 'grace_minutes', 'colour', 'is_active']);
        $shift ??= new HrShift(['company_id' => $company->id]);
        $shift->fill([
            'name' => mb_substr($name, 0, 60),
            'starts_at' => $start,
            'ends_at' => $end,
            'break_minutes' => $break,
            'grace_minutes' => $grace,
            'colour' => $colour,
            'is_active' => (bool) ($input['is_active'] ?? true),
        ])->save();

        $this->audit->record($before === null ? 'hr_shift_created' : 'hr_shift_changed', $actor, 'hr_shift', $shift->id, $before, $shift->only(['company_id', 'name', 'starts_at', 'ends_at', 'break_minutes', 'grace_minutes', 'colour', 'is_active']));

        return $shift;
    }
}
