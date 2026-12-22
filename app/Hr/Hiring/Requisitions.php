<?php

namespace App\Hr\Hiring;

use App\Audit\AuditLogger;
use App\Auth\Role;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Org\Positions;
use App\Models\HrRequisition;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Team\Departments;
use Illuminate\Support\Collection;

/**
 * Job requisitions. A manager or HR raises one as a draft and sends it for approval: first to the requester's own
 * manager, when they have one, then to HR. Nobody approves a requisition they raised, and the HR step is decided by
 * someone other than the manager who approved the first step. An approved requisition takes candidates until it is
 * filled or cancelled. HR here means the HR people who look after the requisition's company; HR who look after only
 * part of the group always name a company they look after. HR may raise a requisition against a position's free seats
 * (App\Hr\Org\Positions); it then takes the position's company.
 */
final class Requisitions
{
    /** What the person raising a requisition fills in. */
    public const FIELDS = ['title', 'department_id', 'company_id', 'grade_id', 'reason', 'replaces_user_id', 'headcount', 'budget_monthly', 'description', 'location', 'employment_type', 'hiring_manager_id', 'position_id'];

    public const MAX_CRITERIA = 12;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly HiringAccess $hiring,
        private readonly SalaryCheck $salaryCheck,
        private readonly Positions $positions,
    ) {}

    /**
     * Saves a new draft. Someone who is not HR always hires for themselves.
     *
     * @param  array<string, mixed>  $input  Any of FIELDS.
     */
    public function raise(array $input, User $actor): HrRequisition
    {
        if (! $this->hiring->canRaise($actor)) {
            throw new LeaveDenied('Only HR and people with a team raise requisitions.');
        }

        $input = array_map(fn (mixed $value): mixed => $value === '' ? null : $value, array_intersect_key($input, array_flip(self::FIELDS)));

        if (($input['reason'] ?? 'new') === 'replacement' && empty($input['replaces_user_id'])) {
            throw new LeaveDenied('Choose the person who left and is being replaced.');
        }

        if (($input['reason'] ?? 'new') !== 'replacement') {
            $input['replaces_user_id'] = null;
        }

        if (($input['replaces_user_id'] ?? null) !== null && $this->access->manages($actor) && ! $this->access->managesGroup($actor)
            && ! $this->access->managed($actor)->constrainUsers(User::query())->whereKey((int) $input['replaces_user_id'])->exists()) {
            throw new LeaveDenied('Choose the person being replaced from the people you look after.');
        }

        if (($input['replaces_user_id'] ?? null) !== null && ! $this->access->manages($actor)
            && ! $this->hiring->replaceable($actor)->whereKey((int) $input['replaces_user_id'])->exists()) {
            throw new LeaveDenied('Choose the person being replaced from the people who reported to you.');
        }

        if (! $this->access->manages($actor) || empty($input['hiring_manager_id'])) {
            $input['hiring_manager_id'] = $actor->id;
        }

        // A requisition against a position hires for its free seats, in its company.
        if (($input['position_id'] ?? null) !== null) {
            $position = $this->positions->assertMayHireFor((int) $input['position_id'], max(1, (int) ($input['headcount'] ?? 1)), $actor);
            $input['company_id'] = $position->company_id;
            $input['department_id'] ??= $position->department_id;
            $input['grade_id'] ??= $position->grade_id;
        }

        if ($this->access->manages($actor) && ! $this->access->managesGroup($actor)) {
            if (empty($input['company_id'])) {
                throw new LeaveDenied('Choose the company the requisition is for.');
            }

            if (! $this->access->managesCompany($actor, (int) $input['company_id'])) {
                throw new LeaveDenied('You can raise a requisition only for a company you look after.');
            }
        }

        $requisition = HrRequisition::query()->create([
            ...$input,
            'reason' => $input['reason'] ?? 'new',
            'headcount' => max(1, (int) ($input['headcount'] ?? 1)),
            'employment_type' => $input['employment_type'] ?? 'employee',
            'budget_monthly' => isset($input['budget_monthly']) ? number_format((float) $input['budget_monthly'], 2, '.', '') : null,
            'requested_by' => $actor->id,
            'status' => HrRequisition::DRAFT,
        ]);

        $this->audit->record('hr_requisition_raised', $actor, 'hr_requisition', $requisition->id, null, $this->facts($requisition));

        return $requisition;
    }

    /** Sends a draft for approval: to the requester's manager when they have one, otherwise straight to HR. */
    public function submit(HrRequisition $requisition, User $actor): HrRequisition
    {
        if ($requisition->requested_by !== $actor->id && ! $this->hiring->managesRequisition($actor, $requisition)) {
            throw new LeaveDenied('Only the person who raised it, or HR, sends it for approval.');
        }

        if ($requisition->status !== HrRequisition::DRAFT) {
            throw new LeaveDenied('This requisition is already '.lcfirst($requisition->statusLabel()).'.');
        }

        $requester = $requisition->requester()->firstOrFail();
        $manager = $requester->reports_to_id !== null && $requester->reports_to_id !== $requester->id
            ? User::query()->where('is_active', true)->find($requester->reports_to_id)
            : null;

        $requisition->update([
            'status' => HrRequisition::WAITING,
            'approval_step' => $manager === null ? HrRequisition::STEP_HR : HrRequisition::STEP_MANAGER,
            'manager_approver_id' => $manager?->id,
            'submitted_at' => now(),
        ]);

        $this->audit->record('hr_requisition_submitted', $actor, 'hr_requisition', $requisition->id, null, ['approval_step' => $requisition->approval_step]);
        $this->askApprovers($requisition);

        return $requisition;
    }

    /**
     * Whether this person decides the requisition at its current step. Never the person who raised it, and at the HR
     * step never the manager who approved the first step.
     */
    public function canDecide(User $actor, HrRequisition $requisition): bool
    {
        if ($requisition->status !== HrRequisition::WAITING || $requisition->requested_by === $actor->id) {
            return false;
        }

        return $requisition->approval_step === HrRequisition::STEP_MANAGER
            ? $requisition->manager_approver_id === $actor->id
            : $this->hiring->managesRequisition($actor, $requisition) && ! $this->approvedManagerStep($actor, $requisition);
    }

    /** Whether this person approved the requisition's manager step. */
    private function approvedManagerStep(User $actor, HrRequisition $requisition): bool
    {
        return $requisition->manager_approved_at !== null && $requisition->manager_approver_id === $actor->id;
    }

    /**
     * The people asked to decide at the current step: the manager, or the HR people of the requisition's company other
     * than the requester (administrators when nobody else looks after it).
     *
     * @return Collection<int, User>
     */
    public function approvers(HrRequisition $requisition): Collection
    {
        if ($requisition->approval_step === HrRequisition::STEP_MANAGER) {
            return User::query()->whereKey($requisition->manager_approver_id)->get();
        }

        $holders = $this->access->hrPeopleForCompany($requisition->company_id, withAdministrators: true)
            ->filter(fn (User $user): bool => $user->id !== $requisition->requested_by && ! $this->approvedManagerStep($user, $requisition));
        $dedicated = $holders->reject(fn (User $user): bool => $user->role === Role::Administrator);

        return ($dedicated->isNotEmpty() ? $dedicated : $holders)->values();
    }

    public function approve(HrRequisition $requisition, ?string $note, User $actor): HrRequisition
    {
        $this->assertMayDecide($requisition, $actor);

        if ($requisition->approval_step === HrRequisition::STEP_MANAGER) {
            $requisition->update(['approval_step' => HrRequisition::STEP_HR, 'manager_approved_at' => now()]);
            $this->audit->record('hr_requisition_manager_approved', $actor, 'hr_requisition', $requisition->id, null, ['note' => $note]);
            $this->askApprovers($requisition);

            return $requisition;
        }

        $requisition->update([
            'status' => HrRequisition::APPROVED,
            'approval_step' => null,
            'decided_by' => $actor->id,
            'decided_at' => now(),
            'decision_note' => $note,
        ]);
        $this->audit->record('hr_requisition_approved', $actor, 'hr_requisition', $requisition->id, null, ['note' => $note]);
        $this->tellDecided($requisition, $actor, 'Requisition approved: '.$requisition->title, 'HR can now add candidates.'.($note ? ' '.$note : ''));

        return $requisition;
    }

    public function decline(HrRequisition $requisition, string $note, User $actor): HrRequisition
    {
        $this->assertMayDecide($requisition, $actor);

        $requisition->update([
            'status' => HrRequisition::DECLINED,
            'approval_step' => null,
            'decided_by' => $actor->id,
            'decided_at' => now(),
            'decision_note' => $note,
        ]);
        $this->audit->record('hr_requisition_declined', $actor, 'hr_requisition', $requisition->id, null, ['note' => $note]);
        $this->tellDecided($requisition, $actor, 'Requisition declined: '.$requisition->title, $note);

        return $requisition;
    }

    /** Closes a requisition as filled or cancelled. Its HR closes it; the requester cancels their own. */
    public function close(HrRequisition $requisition, string $reason, User $actor): HrRequisition
    {
        if (! $this->hiring->managesRequisition($actor, $requisition) && ! ($requisition->requested_by === $actor->id && $reason === 'cancelled')) {
            throw new LeaveDenied('Only HR closes a requisition. You can cancel one you raised.');
        }

        if ($requisition->status === HrRequisition::CLOSED) {
            throw new LeaveDenied('This requisition is already closed.');
        }

        $requisition->update(['status' => HrRequisition::CLOSED, 'approval_step' => null, 'closed_reason' => $reason, 'closed_at' => now()]);
        $this->audit->record('hr_requisition_closed', $actor, 'hr_requisition', $requisition->id, null, ['reason' => $reason]);

        return $requisition;
    }

    /** How many have been hired against it. */
    public function hiredCount(HrRequisition $requisition): int
    {
        return $requisition->applications()->where('stage', 'hired')->count();
    }

    /**
     * Refuses when the requisition takes no more hires: it is not approved and open, or as many people as it asked for
     * have been hired.
     */
    public function assertHasPlace(HrRequisition $requisition): void
    {
        if (! $requisition->isOpen()) {
            throw new LeaveDenied('The requisition "'.$requisition->title.'" is '.($requisition->status === HrRequisition::CLOSED ? 'closed' : lcfirst($requisition->statusLabel())).', so it takes no more offers or hires.');
        }

        if ($this->hiredCount($requisition) >= $requisition->headcount) {
            throw new LeaveDenied('The requisition "'.$requisition->title.'" has filled its headcount of '.$requisition->headcount.', so it takes no more offers or hires.');
        }
    }

    /** Closes the requisition as filled once as many people as it asked for have been hired. */
    public function closeIfFilled(HrRequisition $requisition, User $actor): bool
    {
        if ($requisition->status !== HrRequisition::APPROVED || $this->hiredCount($requisition) < $requisition->headcount) {
            return false;
        }

        $this->close($requisition, 'filled', $actor);

        return true;
    }

    /** One criterion per line; blank lines are dropped and the defaults come back when none are left. */
    public function saveCriteria(HrRequisition $requisition, string $text, User $actor): HrRequisition
    {
        if (! $this->hiring->managesRequisition($actor, $requisition)) {
            throw new LeaveDenied('Only HR changes what interviewers rate.');
        }

        $lines = array_slice(array_values(array_unique(array_filter(array_map(
            fn (string $line): string => mb_substr(trim($line), 0, 60),
            preg_split('/\R/', $text) ?: [],
        ), fn (string $line): bool => $line !== ''))), 0, self::MAX_CRITERIA);

        $before = $requisition->criteriaList();
        $requisition->update(['criteria' => $lines === [] ? null : $lines]);
        $this->audit->record('hr_requisition_criteria_saved', $actor, 'hr_requisition', $requisition->id, ['criteria' => $before], ['criteria' => $requisition->criteriaList()]);

        return $requisition;
    }

    /**
     * The headcount and salary check shown before approving: who is in that department and company today, the
     * headcount already approved for it, and where the budgeted salary sits against the salary range.
     *
     * @return array{scope: string, active: int, approved: int, asked: int, salary: array{status: string, text: string}}
     */
    public function budget(HrRequisition $requisition): array
    {
        $active = Departments::staff(User::query())
            ->when($requisition->department_id !== null, fn ($query) => $query->where('department_id', $requisition->department_id))
            ->when($requisition->company_id !== null, fn ($query) => $query->whereHas('employeeProfile', fn ($profile) => $profile->where('company_id', $requisition->company_id)))
            ->count();

        $approved = (int) HrRequisition::query()
            ->where('status', HrRequisition::APPROVED)
            ->whereKeyNot($requisition->id)
            ->when($requisition->department_id !== null, fn ($query) => $query->where('department_id', $requisition->department_id))
            ->when($requisition->company_id !== null, fn ($query) => $query->where('company_id', $requisition->company_id))
            ->sum('headcount');

        $scope = trim(implode(' at ', array_filter([$requisition->department?->name, $requisition->company?->name]))) ?: 'the whole organisation';
        $budget = $requisition->budget_monthly === null ? null : (float) $requisition->budget_monthly;
        $salary = $this->salaryCheck->check($requisition->company, $requisition->grade, $budget, $requisition->company?->currency ?? 'USD');

        return [
            'scope' => $scope,
            'active' => $active,
            'approved' => $approved,
            'asked' => $requisition->headcount,
            'salary' => ['status' => $salary['status'], 'text' => $salary['text']],
        ];
    }

    /** The plain-text job advert HR copies to a job board by hand. Pay is never in it. */
    public function advert(HrRequisition $requisition): string
    {
        $lines = [$requisition->title];
        $where = array_filter([$requisition->location, $requisition->company?->name]);

        if ($where !== []) {
            $lines[] = implode(', ', $where);
        }

        $lines[] = match ($requisition->employment_type) {
            'consultant' => 'Consultant role',
            'labour' => 'Labour role',
            default => 'Full-time employee',
        }.($requisition->department ? ' in '.$requisition->department->name : '');
        $lines[] = '';
        $lines[] = trim((string) $requisition->description) ?: 'About the role: describe the job here.';
        $lines[] = '';
        $lines[] = 'To apply, send your CV to our HR team.';

        return implode("\n", $lines);
    }

    private function assertMayDecide(HrRequisition $requisition, User $actor): void
    {
        if ($requisition->status !== HrRequisition::WAITING) {
            throw new LeaveDenied('This requisition is not waiting for approval.');
        }

        if ($requisition->requested_by === $actor->id) {
            throw new LeaveDenied('Someone else approves a requisition you raised.');
        }

        if ($requisition->approval_step === HrRequisition::STEP_HR && $this->hiring->managesRequisition($actor, $requisition) && $this->approvedManagerStep($actor, $requisition)) {
            throw new LeaveDenied('You approved this requisition as the manager, so someone else in HR approves it now.');
        }

        if (! $this->canDecide($actor, $requisition)) {
            throw new LeaveDenied($requisition->approval_step === HrRequisition::STEP_MANAGER
                ? 'This requisition is waiting for '.($requisition->managerApprover?->name ?? 'the requester\'s manager').' first.'
                : 'Only HR approves a requisition at this step.');
        }
    }

    private function askApprovers(HrRequisition $requisition): void
    {
        $requester = $requisition->requester?->name ?? 'Someone';

        foreach ($this->approvers($requisition) as $approver) {
            $approver->notify(new HrNotice(
                HrNotice::REQUISITION_WAITING,
                'Requisition waiting for you: '.$requisition->title,
                $requester.' asks to hire '.$requisition->headcount.' '.($requisition->headcount === 1 ? 'person' : 'people').'.',
                route('hr.hiring.requisitions.show', $requisition),
            ));
        }
    }

    private function tellDecided(HrRequisition $requisition, User $actor, string $title, string $body): void
    {
        $people = User::query()->whereKey(array_filter([$requisition->requested_by, $requisition->hiring_manager_id]))->get();

        foreach ($people->reject(fn (User $user): bool => $user->id === $actor->id) as $person) {
            $person->notify(new HrNotice(HrNotice::REQUISITION_DECIDED, $title, $body, route('hr.hiring.requisitions.show', $requisition)));
        }
    }

    /** @return array<string, mixed> */
    private function facts(HrRequisition $requisition): array
    {
        return $requisition->only(['title', 'department_id', 'company_id', 'grade_id', 'reason', 'replaces_user_id', 'headcount', 'employment_type', 'hiring_manager_id']);
    }
}
