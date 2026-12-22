<?php

namespace App\Hr\Approvals;

use App\Audit\AuditLogger;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Models\HrApprovalDelegation;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Team\Departments;
use Carbon\CarbonImmutable;

/**
 * Cover during leave. When asking for leave a person may name a colleague to cover for them. Once the leave is
 * approved, the colleague stands in for the leave's dates: it is a delegation (App\Hr\Approvals\Delegations) tied to
 * the leave, so what waits for the person as a manager waits for the colleague too. While it runs, the person's work
 * notices (things to decide or do, never their own pay, leave or documents) reach the colleague as well, and the
 * colleague may tick off the person's open tasks. Declining or cancelling the leave ends the cover.
 */
final class LeaveCover
{
    /**
     * The kinds of notice that ask the reader to decide or do something at work, and so also reach whoever covers for
     * them. Leave requests, trips, expense claims, attendance explanations and their reminders are left out: as the
     * stand-in for a manager step, the colleague already receives those directly (ManagerStep::withDelegates).
     */
    public const WORK_KINDS = [
        HrNotice::TASK_ASSIGNED, HrNotice::LETTER_REQUESTED, HrNotice::REQUEST_RAISED, HrNotice::REQUEST_LATE,
        HrNotice::MOVEMENT_WAITING, HrNotice::CHANGE_REQUESTED, HrNotice::COMP_OFF_REQUESTED, HrNotice::RESIGNATION_SUBMITTED,
        HrNotice::EXIT_APPROVAL, HrNotice::REQUISITION_WAITING, HrNotice::INTERVIEW_ASSIGNED, HrNotice::APPRAISAL_STEP,
        HrNotice::PROBATION_REVIEW, HrNotice::DOCUMENT_SUBMITTED,
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Checks a colleague named to cover: active staff other than the person.
     *
     * @throws LeaveDenied when they cannot cover
     */
    public function check(User $person, ?int $replacementId): ?User
    {
        if ($replacementId === null) {
            return null;
        }

        if ($replacementId === $person->id) {
            throw new LeaveDenied('Choose a colleague to cover for you, not yourself.');
        }

        return Departments::staff(User::query())->whereKey($replacementId)->first()
            ?? throw new LeaveDenied('The colleague covering must be an active member of staff.');
    }

    /** Tells the colleague they were asked to cover, while the leave waits for approval. */
    public function asked(LeaveRequest $leave): void
    {
        $leave->replacement?->notify(new HrNotice(
            HrNotice::APPROVAL_DELEGATED,
            $leave->user?->name.' asked you to cover for them',
            'During their leave, '.$leave->period().', once it is approved: you will receive their work notices and tasks, and decide what waits for them as a manager.',
            route('hr.index').'#standing-in',
        ));
    }

    /** Starts the cover for approved leave. Another stand-in already named for some of those days is left as it is. */
    public function start(LeaveRequest $leave, User $actor): ?HrApprovalDelegation
    {
        $person = $leave->user;
        $colleague = $leave->replacement;

        if ($person === null || $colleague === null || ! $colleague->is_active || $leave->ends_on->lessThan(LeaveDesk::today())) {
            return null;
        }

        $taken = HrApprovalDelegation::query()->where('delegator_id', $person->id)->whereNull('ended_at')
            ->whereDate('starts_on', '<=', $leave->ends_on->toDateString())->whereDate('ends_on', '>=', $leave->starts_on->toDateString())
            ->exists();

        if ($taken) {
            $colleague->notify(new HrNotice(
                HrNotice::APPROVAL_DELEGATED,
                $person->name.'\'s leave is approved',
                $leave->period().'. '.$person->name.' already has someone deciding for them on some of those days, so nothing more was set up. Check with them.',
                route('hr.index'),
            ));

            return null;
        }

        $cover = HrApprovalDelegation::query()->create([
            'delegator_id' => $person->id,
            'delegate_id' => $colleague->id,
            'leave_request_id' => $leave->id,
            'starts_on' => $leave->starts_on->toDateString(),
            'ends_on' => $leave->ends_on->toDateString(),
            'note' => 'Cover during leave',
            'created_by' => $actor->id,
        ]);
        $this->audit->record('hr_leave_cover_started', $actor, 'hr_approval_delegation', $cover->id, null, [
            'leave_request_id' => $leave->id, 'delegator_id' => $person->id, 'delegate_id' => $colleague->id,
        ]);

        $colleague->notify(new HrNotice(
            HrNotice::APPROVAL_DELEGATED,
            'You cover for '.$person->name,
            $leave->period().'. Their work notices and tasks reach you too, and you decide what waits for them as a manager.',
            route('hr.index').'#standing-in',
        ));

        return $cover;
    }

    /** Ends the cover of leave that was cancelled, and tells the colleague. */
    public function stop(LeaveRequest $leave, User $actor): void
    {
        $cover = HrApprovalDelegation::query()->where('leave_request_id', $leave->id)->whereNull('ended_at')->first();

        if ($cover === null) {
            if ($leave->replacement !== null && $leave->replacement_id !== $actor->id) {
                $leave->replacement->notify(new HrNotice(
                    HrNotice::APPROVAL_DELEGATED,
                    'No need to cover for '.$leave->user?->name,
                    'Their leave, '.$leave->period().', will not go ahead.',
                    route('hr.index'),
                ));
            }

            return;
        }

        $cover->update(['ended_at' => now(), 'ended_by' => $actor->id]);
        $this->audit->record('hr_leave_cover_ended', $actor, 'hr_approval_delegation', $cover->id, null, ['leave_request_id' => $leave->id]);
        $cover->delegate?->notify(new HrNotice(
            HrNotice::APPROVAL_DELEGATED,
            'You no longer cover for '.$leave->user?->name,
            'Their leave, '.$leave->period().', was cancelled.',
            route('hr.index'),
        ));
    }

    /** Who covers for the person on the day (today when none is given), when they are on leave with cover. */
    public function coverOf(User $person, ?CarbonImmutable $on = null): ?User
    {
        $cover = HrApprovalDelegation::query()->activeOn($on ?? LeaveDesk::today())
            ->where('delegator_id', $person->id)->whereNotNull('leave_request_id')->with('delegate')->first();

        return $cover?->delegate?->is_active ? $cover->delegate : null;
    }

    /**
     * The people this colleague covers for on the day (today when none is given).
     *
     * @return list<int>
     */
    public function coveredIdsFor(User $colleague, ?CarbonImmutable $on = null): array
    {
        return HrApprovalDelegation::query()->activeOn($on ?? LeaveDesk::today())
            ->where('delegate_id', $colleague->id)->whereNotNull('leave_request_id')
            ->pluck('delegator_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
    }

    /** Sends a copy of a work notice to whoever covers for the reader today. A copy is never passed on again. */
    public function forward(User $reader, HrNotice $notice): void
    {
        if ($notice->coverFor !== null || ! in_array($notice->kind, self::WORK_KINDS, true)) {
            return;
        }

        $colleague = $this->coverOf($reader);

        if ($colleague === null || $colleague->id === $reader->id) {
            return;
        }

        $colleague->notify(new HrNotice(
            $notice->kind,
            'For '.$reader->name.' (on leave): '.$notice->title,
            $notice->body,
            $notice->url,
            coverFor: $reader->id,
        ));
    }
}
