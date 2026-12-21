<?php

namespace App\Hr\Approvals;

use App\Hr\Access\HrScopes;
use App\Models\Department;
use App\Models\HrApprovalStandIn;
use App\Models\HrLeaveApprovalStep;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Team\Departments;
use Illuminate\Support\Collection;

/**
 * Leave requests in a company where HR set more than one approval step (ApprovalSettings::leaveSteps). The steps are
 * fixed when the request is made, from the company's list: a step whose condition is not met ("longer than N days")
 * is left out, and so is one with nobody to decide it (no manager's manager, no department head, a named person no
 * longer active) or whose approver already decides an earlier step. A line-manager step with no manager goes to HR,
 * as a request does today. When nothing is left, the request follows today's rule.
 *
 * The request waits at its lowest open step. That step's approver decides it, or their delegate, or the person it was
 * escalated to; HR who look after the person may stand in at any step, as they may decide any leave today. Nobody
 * decides two steps of the same request, nobody decides their own, and leave HR asked for on someone's behalf is
 * never decided by the one who asked, nor by HR standing in where the step has an approver. Approving the last step
 * approves the request; declining any step declines it.
 */
final class LeaveChain
{
    public function __construct(
        private readonly ApprovalSettings $settings,
        private readonly Delegations $delegations,
        private readonly ManagerStep $managerStep,
        private readonly HrScopes $scopes,
    ) {}

    /**
     * Fixes the steps of a new request. Empty when the person's company follows today's rule.
     *
     * @return Collection<int, HrLeaveApprovalStep>
     */
    public function start(LeaveRequest $request, User $person): Collection
    {
        $configured = $this->settings->leaveSteps($person);

        if ($configured === null) {
            return collect();
        }

        $kept = [];
        $seen = [];

        foreach ($configured as $step) {
            if ($step['over_days'] !== null && ! ($request->days > $step['over_days'])) {
                continue;
            }

            $approver = $this->resolve($step, $person);

            if ($approver === false) {
                continue;
            }

            $key = $approver === null ? 'hr' : 'user:'.$approver;

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $kept[] = ['type' => $approver === null && $step['type'] === ApprovalSettings::LINE_MANAGER ? ApprovalSettings::HR : $step['type'], 'approver_id' => $approver];
        }

        $steps = collect();

        foreach ($kept as $index => $step) {
            $steps->push(HrLeaveApprovalStep::query()->create([
                'leave_request_id' => $request->id,
                'position' => $index + 1,
                'type' => $step['type'],
                'approver_id' => $step['approver_id'],
            ]));
        }

        return $steps;
    }

    /**
     * Who decides a step: a person's id, null for the person's HR, or false when nobody can and the step is left out.
     *
     * @param  array{type: string, person_id: int|null, over_days: float|null}  $step
     */
    private function resolve(array $step, User $person): int|false|null
    {
        $active = fn (?User $user): bool => $user !== null && $user->is_active && $user->id !== $person->id;
        $manager = $person->reportsTo;

        return match ($step['type']) {
            ApprovalSettings::LINE_MANAGER => $active($manager) ? $manager->id : null,
            ApprovalSettings::MANAGERS_MANAGER => $active($manager) && $active($manager->reportsTo) && $manager->reportsTo->id !== $manager->id ? $manager->reportsTo->id : false,
            ApprovalSettings::DEPARTMENT_HEAD => $this->headOf($person) ?? false,
            ApprovalSettings::HR => null,
            ApprovalSettings::PERSON => $step['person_id'] !== null && $step['person_id'] !== $person->id
                && Departments::staff(User::query())->whereKey($step['person_id'])->exists() ? (int) $step['person_id'] : false,
            default => false,
        };
    }

    /** The head of the person's department, when there is one and it is not the person. */
    public function headOf(User $person): ?int
    {
        $head = $person->department_id === null ? null : Department::query()->active()->with('head')->find($person->department_id)?->head;

        return $head !== null && $head->is_active && $head->id !== $person->id ? $head->id : null;
    }

    /** @return Collection<int, HrLeaveApprovalStep> */
    public function steps(LeaveRequest $request): Collection
    {
        return HrLeaveApprovalStep::query()->where('leave_request_id', $request->id)->with('approver:id,name', 'decider:id,name')->orderBy('position')->get();
    }

    public function isChained(LeaveRequest $request): bool
    {
        return HrLeaveApprovalStep::query()->where('leave_request_id', $request->id)->exists();
    }

    /** The step the request waits at: its lowest open one. */
    public function current(LeaveRequest $request): ?HrLeaveApprovalStep
    {
        return HrLeaveApprovalStep::query()->where('leave_request_id', $request->id)->where('status', HrLeaveApprovalStep::OPEN)->orderBy('position')->first();
    }

    /** Whether approving the current step approves the request. */
    public function isLast(LeaveRequest $request): bool
    {
        return HrLeaveApprovalStep::query()->where('leave_request_id', $request->id)->where('status', HrLeaveApprovalStep::OPEN)->count() <= 1;
    }

    /** May the actor decide the step a chained request waits at. */
    public function canDecide(User $actor, LeaveRequest $request): bool
    {
        $person = $request->user;
        $step = $this->current($request);

        if ($person === null || $step === null || $request->user_id === $actor->id || $request->requested_by === $actor->id) {
            return false;
        }

        $decidedEarlier = HrLeaveApprovalStep::query()->where('leave_request_id', $request->id)
            ->where('status', HrLeaveApprovalStep::APPROVED)->where('decided_by', $actor->id)->exists();

        if ($decidedEarlier) {
            return false;
        }

        $isTheirHr = $this->scopes->managed($actor)->covers($person);

        if ($step->approver_id === null) {
            return $isTheirHr;
        }

        return $this->standIn($actor, $request, $step) !== null || $step->approver_id === $actor->id || ($isTheirHr && ! $request->isOnBehalf());
    }

    /**
     * How the actor stands in for the approver of the current step: by delegation, by escalation (a line-manager step
     * only), or null.
     */
    public function standIn(User $actor, LeaveRequest $request, ?HrLeaveApprovalStep $step = null): ?string
    {
        $step ??= $this->current($request);

        if ($step === null || $step->approver_id === null || $step->approver_id === $actor->id || $request->user_id === $actor->id) {
            return null;
        }

        if ($this->delegations->standsInFor($actor, $step->approver_id)) {
            return HrApprovalStandIn::DELEGATION;
        }

        return $step->type === ApprovalSettings::LINE_MANAGER && in_array($request->id, $this->managerStep->escalatedIds($actor, ManagerStep::LEAVE), true)
            ? HrApprovalStandIn::ESCALATION
            : null;
    }

    /**
     * Closes the current step as approved or declined by the actor. A decline also closes the steps after it.
     */
    public function close(LeaveRequest $request, User $actor, bool $approve): ?HrLeaveApprovalStep
    {
        $step = $this->current($request);

        if ($step === null) {
            return null;
        }

        $step->update(['status' => $approve ? HrLeaveApprovalStep::APPROVED : HrLeaveApprovalStep::DECLINED, 'decided_by' => $actor->id, 'decided_at' => now()]);

        if (! $approve) {
            $this->closeAll($request);
        }

        return $step;
    }

    /** Closes every open step: the request was declined or cancelled. */
    public function closeAll(LeaveRequest $request): void
    {
        HrLeaveApprovalStep::query()->where('leave_request_id', $request->id)->where('status', HrLeaveApprovalStep::OPEN)->update(['status' => HrLeaveApprovalStep::CLOSED]);
    }

    /**
     * Who is told a step waits for them: its approver and their active delegates, or the person's HR.
     *
     * @return Collection<int, User>
     */
    public function approvers(HrLeaveApprovalStep $step, User $person): Collection
    {
        if ($step->approver_id === null) {
            return $this->scopes->hrPeopleFor($person)->reject(fn (User $user): bool => $user->id === $person->id)->values();
        }

        $approver = User::query()->find($step->approver_id);

        return $approver === null ? collect() : $this->managerStep->withDelegates(collect([$approver]), $person, $approver->id);
    }

    /** "Step 2 of 3: department head (Huda Head)". */
    public function describe(HrLeaveApprovalStep $step, int $of): string
    {
        return 'Step '.$step->position.' of '.$of.': '.lcfirst(ApprovalSettings::STEP_TYPES[$step->type] ?? $step->type).($step->approver ? ' ('.$step->approver->name.')' : '');
    }
}
