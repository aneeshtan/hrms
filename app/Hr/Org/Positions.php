<?php

namespace App\Hr\Org;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Models\EmployeeProfile;
use App\Models\HrPosition;
use App\Models\HrRequisition;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Positions as budgeted seats. HR keeps the positions of the companies and branches it looks after: a title, the
 * department and grade, the position it reports to, how many people it is budgeted for, whether it is open, frozen or
 * closed, and the dates it is in force. A person fills a position when their file names it, their account is active
 * and their last working day has not passed; so a leaver's seat is free again the day after they go, and the file
 * keeps the position for the record. Vacancies are the budget less the people filling it.
 *
 * A person is put in a position by HR who looks after them, on their file (like their place in the organisation), or
 * through an approved movement or onboarding, which have their own checks. A position takes people only while it is
 * open, in force and has a free seat, and only people of its own company or branch. A requisition may be raised
 * against a position's free seats, never more than are free after the requisitions already open on it.
 *
 * All of it is optional: with no positions, nothing else in the People area changes.
 */
final class Positions
{
    public const FIELDS = ['title', 'company_id', 'department_id', 'grade_id', 'reports_to_position_id', 'headcount', 'status', 'starts_on', 'ends_on'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
    ) {}

    /**
     * The positions of the companies and branches this person looks after for HR.
     *
     * @return Builder<HrPosition>
     */
    public function query(User $actor): Builder
    {
        return $this->access->managed($actor)->constrainByCompany(HrPosition::query());
    }

    /** Whether anyone in the group keeps positions at all: the forms that name one show it only then. */
    public function inUse(): bool
    {
        return HrPosition::query()->exists();
    }

    /**
     * Adds a position, or changes one.
     *
     * @param  array<string, mixed>  $input  Any of FIELDS.
     */
    public function save(?HrPosition $position, array $input, User $actor): HrPosition
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $input = array_map(fn (mixed $value): mixed => $value === '' ? null : $value, array_intersect_key($input, array_flip(self::FIELDS)));

        if ($position !== null) {
            $this->access->authorizeCompany($actor, $position->company_id);
        }

        $position ??= new HrPosition;
        $before = $position->exists ? $this->facts($position) : null;

        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $input)) {
                $position->{$field} = $input[$field];
            }
        }

        $this->access->authorizeCompany($actor, $position->company_id === null ? null : (int) $position->company_id);
        $this->assertSound($position);

        $position->created_by ??= $actor->id;
        $position->save();

        $this->audit->record($before === null ? 'hr_position_added' : 'hr_position_changed', $actor, 'hr_position', $position->id, $before, $this->facts($position));

        return $position;
    }

    /**
     * How many people fill each position today.
     *
     * @param  iterable<int>  $positionIds
     * @return array<int, int>
     */
    public function filled(iterable $positionIds): array
    {
        $ids = collect($positionIds)->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();

        if ($ids === []) {
            return [];
        }

        return $this->fillers()
            ->whereIn('employee_profiles.position_id', $ids)
            ->selectRaw('employee_profiles.position_id as position_id, count(*) as people')
            ->groupBy('employee_profiles.position_id')
            ->pluck('people', 'position_id')
            ->mapWithKeys(fn (mixed $people, mixed $id): array => [(int) $id => (int) $people])
            ->all();
    }

    /** The free seats of a position: its budget less the people filling it, never below nothing. */
    public function vacancies(HrPosition $position, ?int $filled = null): int
    {
        return max(0, $position->headcount - ($filled ?? ($this->filled([$position->id])[$position->id] ?? 0)));
    }

    /** The status shown: "filled" for an open position with every seat taken. */
    public static function shownStatus(HrPosition $position, int $filled): string
    {
        return $position->status === HrPosition::OPEN && $filled >= $position->headcount ? HrPosition::FILLED : $position->status;
    }

    /**
     * The people who fill the position today, by name.
     *
     * @return Collection<int, User>
     */
    public function holders(HrPosition $position): Collection
    {
        return User::query()
            ->whereIn('id', $this->fillers()->where('employee_profiles.position_id', $position->id)->select('employee_profiles.user_id'))
            ->with('employeeProfile:id,user_id,designation,left_on')
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * The seats still free for a new requisition: the vacancies less the people the open requisitions against the
     * position are still to hire.
     */
    public function freeForHiring(HrPosition $position, ?int $exceptRequisitionId = null): int
    {
        $pending = HrRequisition::query()
            ->where('position_id', $position->id)
            ->whereIn('status', [HrRequisition::DRAFT, HrRequisition::WAITING, HrRequisition::APPROVED])
            ->when($exceptRequisitionId !== null, fn ($query) => $query->whereKeyNot($exceptRequisitionId))
            ->withCount(['applications as hired_count' => fn ($query) => $query->where('stage', 'hired')])
            ->get(['id', 'headcount'])
            ->sum(fn (HrRequisition $requisition): int => max(0, $requisition->headcount - (int) $requisition->hired_count));

        return max(0, $this->vacancies($position) - $pending);
    }

    /**
     * Checks a requisition may be raised against the position for this many people, by HR who looks after it. Gives
     * back the position, whose company the requisition then takes.
     */
    public function assertMayHireFor(int $positionId, int $headcount, User $actor): HrPosition
    {
        $position = HrPosition::query()->find($positionId);

        if ($position === null || ! $this->access->manages($actor) || ! $this->access->managesCompany($actor, $position->company_id)) {
            throw new LeaveDenied('Choose a position of a company you look after. Only HR raises a requisition against a position.');
        }

        if (! $position->takesPeople(LeaveDesk::today())) {
            throw new LeaveDenied('The position "'.$position->title.'" is '.lcfirst(HrPosition::SHOWN_STATUSES[$position->status] ?? $position->status).' or out of its dates, so nobody is hired for it.');
        }

        $free = $this->freeForHiring($position);

        if ($headcount > $free) {
            throw new LeaveDenied('The position "'.$position->title.'" has '.$free.' '.($free === 1 ? 'seat' : 'seats').' free for hiring, after the requisitions already open on it.');
        }

        return $position;
    }

    /**
     * Checks HR may name the position in a movement it prepares: an open position of a company it looks after. Its
     * free seat is checked when the movement reaches the file.
     */
    public function assertMayMoveInto(int $positionId, User $actor): HrPosition
    {
        $position = HrPosition::query()->find($positionId);

        if ($position === null || ! $this->access->managesCompany($actor, $position->company_id)) {
            throw new LeaveDenied('Choose a position of a company you look after.');
        }

        if ($position->status !== HrPosition::OPEN) {
            throw new LeaveDenied('The position "'.$position->title.'" is '.lcfirst(HrPosition::STATUSES[$position->status] ?? $position->status).', so nobody moves into it.');
        }

        return $position;
    }

    /**
     * Puts a person in a position, or takes them out of theirs with null. HR must look after the person and the
     * position's company, unless an approved movement or onboarding is writing it ($approved), whose own checks have
     * run. The position must be of the company or branch on the person's file, take people and have a free seat.
     */
    public function assign(User $person, ?HrPosition $position, User $actor, bool $approved = false): EmployeeProfile
    {
        if (! $approved) {
            Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
            $this->access->authorizePerson($actor, $person);

            if ($position !== null) {
                $this->access->authorizeCompany($actor, $position->company_id);
            }
        }

        return DB::transaction(function () use ($person, $position, $actor): EmployeeProfile {
            $profile = EmployeeProfile::query()->firstOrNew(['user_id' => $person->id]);
            $before = $profile->position_id;

            if ($position !== null && $before !== $position->id) {
                $position = HrPosition::query()->lockForUpdate()->findOrFail($position->id);

                if ($profile->company_id === null || (int) $profile->company_id !== $position->company_id) {
                    throw new LeaveDenied('The position "'.$position->title.'" belongs to another company or branch. Place '.$person->name.' there first, or choose a position of their own company.');
                }

                if (! $position->takesPeople(LeaveDesk::today())) {
                    throw new LeaveDenied('The position "'.$position->title.'" is '.lcfirst(HrPosition::SHOWN_STATUSES[$position->status] ?? $position->status).' or out of its dates, so nobody new fills it.');
                }

                if ($this->vacancies($position) < 1) {
                    throw new LeaveDenied('Every seat of "'.$position->title.'" is taken. Raise its budget, or move someone out of it first.');
                }
            }

            $profile->position_id = $position?->id;

            if (! $profile->isDirty('position_id')) {
                return $profile;
            }

            $profile->save();
            $this->audit->record('employee_position_saved', $actor, 'user', $person->id, ['position_id' => $before], ['position_id' => $profile->position_id]);

            return $profile;
        });
    }

    /**
     * Budget, people filling the seats and vacancies by company and department, for the positions that are not
     * closed. Frozen seats are counted apart: they are budgeted but not to be filled.
     *
     * @return list<array{company: string, department: string, positions: int, budget: int, filled: int, vacant: int, frozen: int}>
     */
    public function summary(User $actor): array
    {
        $positions = $this->query($actor)
            ->where('status', '!=', HrPosition::CLOSED)
            ->with(['company:id,name', 'department:id,name'])
            ->get(['id', 'company_id', 'department_id', 'headcount', 'status']);
        $filled = $this->filled($positions->pluck('id'));
        $rows = [];

        foreach ($positions as $position) {
            $key = $position->company_id.'|'.($position->department_id ?? 0);
            $rows[$key] ??= [
                'company' => (string) $position->company?->name,
                'department' => $position->department?->name ?? 'No department',
                'positions' => 0, 'budget' => 0, 'filled' => 0, 'vacant' => 0, 'frozen' => 0,
            ];
            $people = $filled[$position->id] ?? 0;
            $rows[$key]['positions']++;
            $rows[$key]['budget'] += $position->headcount;
            $rows[$key]['filled'] += $people;

            if ($position->status === HrPosition::FROZEN) {
                $rows[$key]['frozen'] += max(0, $position->headcount - $people);
            } else {
                $rows[$key]['vacant'] += $this->vacancies($position, $people);
            }
        }

        usort($rows, fn (array $a, array $b): int => [$a['company'], $a['department']] <=> [$b['company'], $b['department']]);

        return $rows;
    }

    /**
     * The positions HR may put people in, for a form: open, in force and of a company it looks after, each with
     * its free seats. The one the person already fills is kept in the list.
     *
     * @return Collection<int, array{id: int, label: string, company_id: int, free: int}>
     */
    public function choicesFor(User $actor, ?int $keepId = null): Collection
    {
        $today = LeaveDesk::today();
        $positions = $this->query($actor)
            ->where(fn ($query) => $query->where('status', HrPosition::OPEN)->when($keepId !== null, fn ($keep) => $keep->orWhere('id', $keepId)))
            ->with('company:id,name')
            ->orderBy('title')
            ->limit(500)
            ->get();
        $filled = $this->filled($positions->pluck('id'));

        return $positions
            ->filter(fn (HrPosition $position): bool => $position->id === $keepId || $position->takesPeople($today))
            ->map(fn (HrPosition $position): array => [
                'id' => $position->id,
                'label' => $position->title.' · '.$position->company?->name,
                'company_id' => $position->company_id,
                'free' => $this->vacancies($position, $filled[$position->id] ?? 0),
            ])
            ->values();
    }

    /**
     * The files that fill a seat today: an active account whose last working day has not passed.
     *
     * @return Builder<EmployeeProfile>
     */
    private function fillers(): Builder
    {
        return EmployeeProfile::query()
            ->join('users', 'users.id', '=', 'employee_profiles.user_id')
            ->where('users.is_active', true)
            ->whereNotNull('employee_profiles.position_id')
            ->where(fn ($query) => $query->whereNull('employee_profiles.left_on')->orWhereDate('employee_profiles.left_on', '>=', LeaveDesk::today()->toDateString()));
    }

    /** Refuses a position that does not hold together. */
    private function assertSound(HrPosition $position): void
    {
        if (! isset(HrPosition::STATUSES[$position->status])) {
            throw new LeaveDenied('Choose open, frozen or closed.');
        }

        if ($position->starts_on !== null && $position->ends_on !== null && $position->ends_on->lessThan($position->starts_on)) {
            throw new LeaveDenied('The position cannot end before it starts.');
        }

        if ($position->reports_to_position_id !== null) {
            $chain = [];
            $at = (int) $position->reports_to_position_id;

            if (! HrPosition::query()->whereKey($at)->exists()) {
                throw new LeaveDenied('Choose the position it reports to from the list.');
            }

            while ($at !== 0) {
                if (($position->exists && $at === $position->id) || isset($chain[$at])) {
                    throw new LeaveDenied('A position cannot report to itself, directly or through others.');
                }

                $chain[$at] = true;
                $at = (int) HrPosition::query()->whereKey($at)->value('reports_to_position_id');
            }
        }

        if ($position->exists) {
            $filled = $this->filled([$position->id])[$position->id] ?? 0;

            if ($position->status === HrPosition::CLOSED && $filled > 0) {
                throw new LeaveDenied($filled.' '.($filled === 1 ? 'person fills' : 'people fill').' "'.$position->title.'". Move them to another position before closing it.');
            }

            if ($position->headcount < $filled) {
                throw new LeaveDenied($filled.' people fill "'.$position->title.'", so its budget cannot be fewer.');
            }

            if ($position->isDirty('company_id') && $filled > 0) {
                throw new LeaveDenied('People fill "'.$position->title.'", so it stays in its company. Add a position in the other company instead.');
            }
        }
    }

    /** @return array<string, mixed> */
    private function facts(HrPosition $position): array
    {
        return [
            ...$position->only(self::FIELDS),
            'starts_on' => $position->starts_on?->toDateString(),
            'ends_on' => $position->ends_on?->toDateString(),
        ];
    }
}
