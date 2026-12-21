<?php

namespace App\Hr\Movements;

use App\Audit\AuditLogger;
use App\Auth\Role;
use App\Hr\Access\PersonChoices;
use App\Hr\EmployeeFiles;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Org\Organisation;
use App\Hr\Org\Pay;
use App\Hr\Org\Positions;
use App\Hr\Org\ReportingLines;
use App\Hr\Org\StaffFile;
use App\Hr\Payroll\PayAccess;
use App\Models\Department;
use App\Models\EmployeeMovement;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrPosition;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Team\Departments;
use App\Team\TeamActionDenied;
use App\Team\TeamMembers;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Movements: a transfer, promotion, change of role, manager or pay, a rehire, or a correction of a wrong entry, each
 * from a date on. One person in HR prepares it and a different one, or an administrator, approves it; nobody approves
 * a movement they prepared or one about themselves. An approved movement reaches the staff file on its effective
 * date: at once when that date has come, otherwise through the daily `hr:apply-movements` run. Pay figures are
 * kept encrypted, apart from the other changes, and never go into the audit log or a notice.
 */
final class Movements
{
    /** The fields kept on the person's account rather than their employee file. */
    public const USER_FIELDS = ['department_id', 'reports_to_id'];

    /** The position the person fills (App\Hr\Org\Positions), for groups that keep positions. */
    public const POSITION_FIELD = 'position_id';

    /** What a rehire clears from the file, kept in the movement for the history. */
    public const EXIT_FIELDS = ['left_on', 'exit_type', 'exit_reason', 'resigned_on', 'rehire_eligible'];

    public const FIELD_LABELS = [
        'company_id' => 'Company',
        'grade_id' => 'Grade',
        'cost_centre_id' => 'Cost centre',
        'designation' => 'Designation',
        'employment_type' => 'Employment type',
        'department_id' => 'Department',
        'reports_to_id' => 'Reports to',
        'position_id' => 'Position',
        'dotted_line_id' => 'Also answers to',
        'hr_partner_id' => 'HR partner',
        'joined_on' => 'Joined on',
        'left_on' => 'Last working day',
        'exit_type' => 'How it ended',
        'exit_reason' => 'Reason for leaving',
        'resigned_on' => 'Resigned on',
        'rehire_eligible' => 'May be rehired',
        'employee_no' => 'Employee number',
        'is_active' => 'Account',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly Organisation $organisation,
        private readonly Pay $pay,
        private readonly EmployeeFiles $files,
        private readonly StaffFile $staffFile,
        private readonly Departments $departments,
        private readonly ReportingLines $reporting,
        private readonly TeamMembers $team,
        private readonly PayAccess $payAccess,
        private readonly PersonChoices $choices,
        private readonly Positions $positions,
    ) {}

    /** @return list<string> The organisation fields a movement can change. */
    public static function fields(): array
    {
        return [...Organisation::PLACE_FIELDS, ...self::USER_FIELDS, self::POSITION_FIELD];
    }

    /**
     * The organisation fields of a person as they stand now.
     *
     * @return array<string, int|string|null>
     */
    public function current(User $person): array
    {
        $profile = EmployeeProfile::query()->where('user_id', $person->id)->first();
        $facts = [];

        foreach (Organisation::PLACE_FIELDS as $field) {
            $facts[$field] = $profile?->{$field};
        }

        $facts['employment_type'] ??= 'employee';

        foreach (self::USER_FIELDS as $field) {
            $facts[$field] = $person->{$field} === null ? null : (int) $person->{$field};
        }

        $facts[self::POSITION_FIELD] = $profile?->position_id;

        return $facts;
    }

    /** Whether the person has left: their account is disabled or their file has a last working day. */
    public function hasLeft(User $person): bool
    {
        return ! $person->is_active || EmployeeProfile::query()->where('user_id', $person->id)->whereNotNull('left_on')->exists();
    }

    /**
     * Prepares a movement. Only what differs from the file today is kept as a change.
     *
     * @param  array{kind: string, effective_on: string, reason: string, fields?: array<string, mixed>, pay?: array<string, mixed>|null, new_employee_no?: bool}  $input
     */
    public function raise(User $person, array $input, User $actor): EmployeeMovement
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $movingTo = ($input['fields']['company_id'] ?? null) ?: null;
        $receiving = $movingTo !== null && ! $this->access->managesPerson($actor, $person) && $this->access->managesCompany($actor, (int) $movingTo);

        if (! $receiving) {
            $this->access->authorizePerson($actor, $person);
        }

        if ($person->id === $actor->id) {
            throw new LeaveDenied('Someone else in HR, or an administrator, prepares a movement about you.');
        }

        $kind = $input['kind'];
        $rehire = $kind === 'rehire';

        if ($rehire && ! $this->hasLeft($person)) {
            throw new LeaveDenied($person->name.' has not left, so there is nothing to rehire. Choose another kind of movement.');
        }

        if (! $rehire && ! $person->is_active) {
            throw new LeaveDenied($person->name.'\'s account is disabled. Raise a rehire to bring them back.');
        }

        $changes = [];
        $current = $this->current($person);

        foreach (self::fields() as $field) {
            if (! array_key_exists($field, $input['fields'] ?? [])) {
                continue;
            }

            $to = $this->clean($field, $input['fields'][$field]);

            if ($to !== $current[$field]) {
                $changes[$field] = ['from' => $current[$field], 'to' => $to];
            }
        }

        foreach (['dotted_line_id', 'hr_partner_id', 'reports_to_id'] as $field) {
            if (($changes[$field]['to'] ?? null) === $person->id) {
                throw new LeaveDenied('Choose someone other than '.$person->name.' themselves.');
            }
        }

        foreach (['dotted_line_id' => 'dotted line manager', 'reports_to_id' => 'manager'] as $field => $what) {
            if (($changes[$field]['to'] ?? null) !== null && ! $this->choices->isColleague((int) $changes[$field]['to'], $person->id)) {
                throw new LeaveDenied('Choose an active colleague as the '.$what.'.');
            }
        }

        if (($changes[self::POSITION_FIELD]['to'] ?? null) !== null) {
            $this->positions->assertMayMoveInto((int) $changes[self::POSITION_FIELD]['to'], $actor);
        }

        if (($changes['hr_partner_id']['to'] ?? null) !== null) {
            $companyId = array_key_exists('company_id', $changes) ? $changes['company_id']['to'] : $current['company_id'];

            if (! $this->choices->mayBeHrPartner($actor, $person, (int) $changes['hr_partner_id']['to'], $companyId === null ? null : (int) $companyId)) {
                throw new LeaveDenied('Choose an HR partner who does HR for '.$person->name.'\'s company.');
            }
        }

        if ($rehire) {
            $profile = EmployeeProfile::query()->where('user_id', $person->id)->first();
            $changes['joined_on'] = ['from' => $profile?->joined_on?->toDateString(), 'to' => $input['effective_on']];

            if (($input['new_employee_no'] ?? false) === true) {
                $changes['employee_no'] = ['from' => $profile?->employee_no, 'to' => null];
            }
        }

        $pay = $this->payFrom($input['pay'] ?? null);

        if ($pay !== null && $receiving) {
            $this->payAccess->authorizeCompany($actor, (int) $movingTo);
        } elseif ($pay !== null) {
            $this->payAccess->authorizePerson($actor, $person);
        }

        if ($kind === 'pay_change' && $pay === null) {
            throw new LeaveDenied('Enter the new pay for a pay change.');
        }

        if ($changes === [] && $pay === null) {
            throw new LeaveDenied('Nothing changes. Change at least one field, or enter new pay.');
        }

        $movement = EmployeeMovement::query()->create([
            'user_id' => $person->id,
            'kind' => $kind,
            'effective_on' => $input['effective_on'],
            'changes' => $changes,
            'pay_change' => $pay === null ? null : json_encode($pay),
            'reason' => $input['reason'],
            'status' => EmployeeMovement::PENDING,
            'created_by' => $actor->id,
        ]);

        $this->audit->record('employee_movement_raised', $actor, 'employee_movement', $movement->id, null, $this->facts($movement));

        foreach ($this->approvers($movement) as $approver) {
            $approver->notify(new HrNotice(
                HrNotice::MOVEMENT_WAITING,
                $movement->kindLabel().' for '.$person->name.' is waiting for approval',
                'From '.$movement->effective_on->format('j M Y').'. Prepared by '.$actor->name.'.',
                route('hr.movements.index').'#waiting',
            ));
        }

        return $movement;
    }

    /**
     * Whether this person may approve or decline the movement: HR or an administrator, never its maker or its subject,
     * who looks after the person. A transfer to another company is approved by HR who looks after the receiving
     * company, so HR of one company never moves someone into another on their own; when the receiving HR raised it
     * (an internal hire), HR who looks after the person where they are now approves it. A movement with new pay needs
     * someone who sees that pay.
     */
    public function canApprove(User $actor, EmployeeMovement $movement): bool
    {
        if (! $this->access->manages($actor) || $actor->id === $movement->created_by || $actor->id === $movement->user_id) {
            return false;
        }

        $person = $movement->relationLoaded('user') && $movement->user !== null ? $movement->user : User::query()->with('employeeProfile')->find($movement->user_id);

        if ($person === null) {
            return false;
        }

        $destination = self::destination($movement);

        $maker = $movement->created_by === null ? null : User::query()->find($movement->created_by);
        $raisedByReceiving = $destination !== null && $maker !== null && ! $this->access->managesPerson($maker, $person);

        if ($destination !== null && ! $raisedByReceiving) {
            return $this->access->managesCompany($actor, $destination)
                && ($movement->pay_change === null || $this->payAccess->coversCompany($actor, $destination));
        }

        return $this->access->managesPerson($actor, $person)
            && ($movement->pay_change === null || $this->payAccess->coversPerson($actor, $person));
    }

    /** The company a movement moves the person to, or null when it does not change their company. */
    public static function destination(EmployeeMovement $movement): ?int
    {
        $change = ($movement->changes ?? [])['company_id'] ?? null;

        return is_array($change) && ($change['to'] ?? null) !== null ? (int) $change['to'] : null;
    }

    /** Whether the person works on the movement at all: HR of the person, or of the company it moves them to. */
    public function concerns(User $actor, EmployeeMovement $movement): bool
    {
        $person = $movement->relationLoaded('user') && $movement->user !== null ? $movement->user : User::query()->with('employeeProfile')->find($movement->user_id);
        $destination = self::destination($movement);

        return ($person !== null && $this->access->managesPerson($actor, $person))
            || ($destination !== null && $this->access->managesCompany($actor, $destination));
    }

    /**
     * Narrows a query of movements to those the person works on: about the people they look after, or moving someone
     * into a company they look after.
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $movements
     * @return TBuilder
     */
    public function constrain(Builder $movements, User $actor): Builder
    {
        $scope = $this->access->managed($actor);

        if ($scope->isAll()) {
            return $movements;
        }

        return $movements->where(fn ($query) => $scope->constrainByUser($query)
            ->when($scope->companyIds !== [], fn ($incoming) => $incoming->orWhereIn('changes->company_id->to', $scope->companyIds)));
    }

    /**
     * Whether the person may see the new pay a movement carries: they see the pay of the person, or of the company a
     * transfer moves them to.
     */
    public function seesPayOf(User $actor, EmployeeMovement $movement): bool
    {
        $person = $movement->relationLoaded('user') && $movement->user !== null ? $movement->user : User::query()->with('employeeProfile')->find($movement->user_id);
        $destination = self::destination($movement);

        return ($person !== null && $this->payAccess->coversPerson($actor, $person))
            || ($destination !== null && $this->payAccess->coversCompany($actor, $destination));
    }

    /**
     * The people asked to approve a movement: the others in HR, or the administrators when its maker is the only one.
     *
     * @return Collection<int, User>
     */
    public function approvers(EmployeeMovement $movement): Collection
    {
        $movement->loadMissing('user.employeeProfile');
        $holders = $this->access->hrPeople(withAdministrators: true)->filter(fn (User $user): bool => $this->canApprove($user, $movement));
        $dedicated = $holders->reject(fn (User $user): bool => $user->role === Role::Administrator);

        return ($dedicated->isNotEmpty() ? $dedicated : $holders)->values();
    }

    /**
     * Approves a movement, and applies it at once when its date has come. When it cannot be applied nothing is
     * saved and it stays waiting.
     */
    public function approve(EmployeeMovement $movement, ?string $note, User $actor): EmployeeMovement
    {
        $this->assertMayDecide($movement, $actor);
        $person = $movement->user()->firstOrFail();

        if ($movement->kind === 'rehire' && $actor->role !== Role::Administrator
            && EmployeeProfile::query()->where('user_id', $person->id)->first()?->rehire_eligible === false) {
            throw new LeaveDenied($person->name.' is marked as not to be rehired, so only an administrator approves this.');
        }

        return DB::transaction(function () use ($movement, $note, $actor): EmployeeMovement {
            $movement->update([
                'status' => EmployeeMovement::APPROVED,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_note' => $note === '' ? null : $note,
            ]);

            $this->audit->record('employee_movement_approved', $actor, 'employee_movement', $movement->id, null, $this->facts($movement));

            if ($movement->effective_on->lessThanOrEqualTo(LeaveDesk::today())) {
                $this->apply($movement);
            }

            return $movement;
        });
    }

    public function decline(EmployeeMovement $movement, string $note, User $actor): EmployeeMovement
    {
        $this->assertMayDecide($movement, $actor);

        $movement->update([
            'status' => EmployeeMovement::DECLINED,
            'decided_by' => $actor->id,
            'decided_at' => now(),
            'decision_note' => $note,
        ]);

        $this->audit->record('employee_movement_declined', $actor, 'employee_movement', $movement->id, null, $this->facts($movement));

        return $movement;
    }

    /** Withdraws a movement that has not reached the file yet. Anyone in HR who works on it may, including its maker. */
    public function cancel(EmployeeMovement $movement, User $actor): EmployeeMovement
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        if (! $this->concerns($actor, $movement)) {
            throw new AuthorizationException('This movement is about someone outside the people you look after.');
        }

        if (! in_array($movement->status, [EmployeeMovement::PENDING, EmployeeMovement::APPROVED], true)) {
            throw new LeaveDenied('This movement is already '.lcfirst(EmployeeMovement::STATUSES[$movement->status] ?? $movement->status).'.');
        }

        $movement->update(['status' => EmployeeMovement::CANCELLED]);
        $this->audit->record('employee_movement_cancelled', $actor, 'employee_movement', $movement->id, null, $this->facts($movement));

        return $movement;
    }

    /**
     * Applies every approved movement whose date has come.
     *
     * @return array{applied: int, failed: list<string>} How many reached the file, and why any did not.
     */
    public function applyDue(CarbonInterface $today): array
    {
        $applied = 0;
        $failed = [];
        $due = EmployeeMovement::query()
            ->where('status', EmployeeMovement::APPROVED)
            ->whereDate('effective_on', '<=', $today->toDateString())
            ->orderBy('effective_on')
            ->orderBy('id')
            ->get();

        foreach ($due as $movement) {
            try {
                DB::transaction(fn () => $this->apply($movement));
                $applied++;
            } catch (Throwable $problem) {
                $failed[] = 'Movement '.$movement->id.': '.$problem->getMessage();
            }
        }

        return ['applied' => $applied, 'failed' => $failed];
    }

    /**
     * Writes an approved movement to the staff file through the services that keep each part of it, in the name of
     * the person who approved it. Call inside a transaction. The "from" of each change is taken afresh, so the
     * history shows what was really replaced.
     */
    private function apply(EmployeeMovement $movement): void
    {
        $person = $movement->user()->firstOrFail();
        $actor = $movement->decider()->first();

        if ($movement->status !== EmployeeMovement::APPROVED || $actor === null) {
            throw new LeaveDenied('Only an approved movement is applied.');
        }

        $changes = $movement->changes ?? [];
        $before = $this->current($person);

        try {
            if ($movement->kind === 'rehire') {
                $changes = $this->rehire($person, $movement, $changes, $actor);
            }

            $place = [];

            foreach (Organisation::PLACE_FIELDS as $field) {
                if (isset($changes[$field])) {
                    $changes[$field]['from'] = $before[$field];
                    $place[$field] = $changes[$field]['to'];
                }
            }

            if ($place !== []) {
                $this->organisation->place($person, $place, $actor);
            }

            if (isset($changes['department_id'])) {
                $changes['department_id']['from'] = $before['department_id'];
                $to = $changes['department_id']['to'];
                $this->departments->move($person, $to === null ? null : Department::query()->findOrFail($to), $actor);
            }

            if (isset($changes['reports_to_id'])) {
                $changes['reports_to_id']['from'] = $before['reports_to_id'];
                $to = $changes['reports_to_id']['to'];
                $this->reporting->setReportsTo($person, $to === null ? null : User::query()->findOrFail($to), $actor);
            }

            if (array_key_exists(self::POSITION_FIELD, $changes)) {
                $changes[self::POSITION_FIELD]['from'] = $before[self::POSITION_FIELD];
                $to = $changes[self::POSITION_FIELD]['to'];
                $this->positions->assign($person, $to === null ? null : HrPosition::query()->findOrFail($to), $actor, approved: true);
            }
        } catch (TeamActionDenied $denied) {
            throw new LeaveDenied($denied->getMessage(), previous: $denied);
        }

        $pay = $movement->pay();

        if ($pay !== null) {
            $this->pay->record($person, [...$pay, 'effective_on' => $movement->effective_on->toDateString(), 'reason' => mb_substr($movement->kindLabel().': '.$movement->reason, 0, 200)], $actor);
        }

        $movement->update(['status' => EmployeeMovement::APPLIED, 'applied_at' => now(), 'changes' => $changes]);
        $this->audit->record('employee_movement_applied', $actor, 'employee_movement', $movement->id, null, $this->facts($movement));
        $this->tellApplied($movement, $person->refresh(), $changes, $pay !== null);
    }

    /**
     * Brings someone back: the account is enabled again through the Team service, the leaving details are cleared
     * from the file into the movement, the joining date is the movement's date, and a new employee number is issued
     * when asked for, the old one being kept as their earlier number.
     *
     * @param  array<string, array{from: mixed, to: mixed}>  $changes
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private function rehire(User $person, EmployeeMovement $movement, array $changes, User $actor): array
    {
        if (! $person->is_active) {
            $this->team->enable($person, $actor);
            $changes['is_active'] = ['from' => false, 'to' => true];
        }

        $profile = EmployeeProfile::query()->firstOrNew(['user_id' => $person->id]);
        $cleared = [];

        foreach (self::EXIT_FIELDS as $field) {
            $value = $profile->{$field};

            if ($value !== null) {
                $changes[$field] = ['from' => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value, 'to' => null];
            }

            $cleared[$field] = null;
        }

        $changes['joined_on'] = ['from' => $profile->joined_on?->toDateString(), 'to' => $movement->effective_on->toDateString()];
        $cleared['joined_on'] = $changes['joined_on']['to'];

        if (array_key_exists('employee_no', $changes)) {
            $companyId = $changes['company_id']['to'] ?? $profile->company_id;
            $company = $companyId === null ? null : HrCompany::query()->find($companyId);

            if ($company === null) {
                throw new LeaveDenied('Place '.$person->name.' in a company so a new employee number can be issued.');
            }

            $old = $profile->employee_no;
            $cleared['employee_no'] = $this->organisation->nextEmployeeNo($company);
            $changes['employee_no'] = ['from' => $old, 'to' => $cleared['employee_no']];

            if ($old !== null) {
                $this->staffFile->savePersonal($person, ['previous_employee_no' => $old], $actor);
            }
        }

        $this->files->save($person, $cleared, array_keys($cleared), $actor);

        return $changes;
    }

    /**
     * Tells the person and their manager that the movement is in effect. No pay figure is ever in a notice, and the
     * manager is not told that pay changed at all.
     *
     * @param  array<string, array{from: mixed, to: mixed}>  $changes
     */
    private function tellApplied(EmployeeMovement $movement, User $person, array $changes, bool $withPay): void
    {
        $labels = array_values(array_intersect_key(self::FIELD_LABELS, array_intersect_key($changes, array_flip(self::fields()))));
        $what = $labels === [] ? '' : ' Changed: '.lcfirst(implode(', ', array_map(lcfirst(...), $labels))).'.';
        $from = 'In effect from '.$movement->effective_on->format('j M Y').'.';
        $url = route('hr.people.file', $person).'#career';

        if ($person->is_active) {
            $person->notify(new HrNotice(
                HrNotice::MOVEMENT_APPLIED,
                'Your '.lcfirst($movement->kindLabel()).' is in effect',
                $from.$what.($withPay ? ' Your pay changes too: see My file.' : ''),
                $url,
            ));
        }

        $manager = $person->reports_to_id === null ? null : User::query()->find($person->reports_to_id);

        if ($manager !== null && $manager->is_active && $manager->id !== $movement->decided_by) {
            $manager->notify(new HrNotice(
                HrNotice::MOVEMENT_APPLIED,
                $movement->kindLabel().' for '.$person->name.' is in effect',
                $from.$what,
                $url,
            ));
        }
    }

    private function assertMayDecide(EmployeeMovement $movement, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        if (! $movement->isPending()) {
            throw new LeaveDenied('This movement is already '.lcfirst(EmployeeMovement::STATUSES[$movement->status] ?? $movement->status).'.');
        }

        if ($actor->id === $movement->created_by) {
            throw new LeaveDenied('Someone else in HR, or an administrator, decides a movement you prepared.');
        }

        if ($actor->id === $movement->user_id) {
            throw new LeaveDenied('Someone else in HR, or an administrator, decides a movement about you.');
        }

        if (! $this->concerns($actor, $movement)) {
            throw new AuthorizationException('This movement is about someone outside the people you look after.');
        }

        if (! $this->canApprove($actor, $movement)) {
            throw new LeaveDenied(self::destination($movement) !== null
                ? 'HR who looks after the company the person moves to decides this transfer, or HR who looks after them now when the receiving HR prepared it. New pay also needs someone who sees it.'
                : 'HR who looks after the person, and sees their pay when it changes, decides this.');
        }
    }

    private function clean(string $field, mixed $value): int|string|null
    {
        if ($value === null || $value === '') {
            return $field === 'employment_type' ? 'employee' : null;
        }

        return in_array($field, ['designation', 'employment_type'], true) ? trim((string) $value) : (int) $value;
    }

    /**
     * @param  array<string, mixed>|null  $pay
     * @return array{currency: string, basic: string, housing: string, transport: string, other: string}|null
     */
    private function payFrom(?array $pay): ?array
    {
        if ($pay === null || ($pay['basic'] ?? '') === '' || $pay['basic'] === null) {
            return null;
        }

        $clean = ['currency' => strtoupper((string) (($pay['currency'] ?? null) ?: 'USD'))];

        foreach (EmployeeMovement::PAY_PARTS as $part) {
            $clean[$part] = number_format((float) ($pay[$part] ?? 0), 2, '.', '');
        }

        return $clean;
    }

    /**
     * What the audit log keeps about a movement: everything but the pay figures.
     *
     * @return array<string, mixed>
     */
    private function facts(EmployeeMovement $movement): array
    {
        return [
            'user_id' => $movement->user_id,
            'kind' => $movement->kind,
            'effective_on' => $movement->effective_on->toDateString(),
            'status' => $movement->status,
            'changes' => $movement->changes,
            'pay_changes' => $movement->pay_change !== null,
        ];
    }
}
