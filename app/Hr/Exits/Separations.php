<?php

namespace App\Hr\Exits;

use App\Audit\AuditLogger;
use App\Documents\DocumentStore;
use App\Documents\MalwareScanner;
use App\Hr\ChecklistKind;
use App\Hr\Checklists;
use App\Hr\EmployeeFiles;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Org\Organisation;
use App\Models\HrSeparation;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Resignations and terminations. A person submits their own resignation, their manager acknowledges it and HR accepts
 * it with the agreed last working day. Only HR prepares a termination, with written evidence, and a second person
 * approves it: never the one who prepared it, the person concerned or their own manager. The system never tells a
 * person about a termination and never shows them one. Agreeing a last day writes it to the employee file; the exit
 * checklist follows, with visa cancellation steps where the company is in the UAE or Oman.
 */
final class Separations
{
    /** Countries where leaving means cancelling a labour card and a residence visa. */
    public const VISA_COUNTRIES = ['AE', 'OM'];

    public const VISA_TASKS = ['Cancel labour card', 'Cancel residence visa'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly ExitRules $rules,
        private readonly Organisation $organisation,
        private readonly EmployeeFiles $files,
        private readonly Checklists $checklists,
        private readonly DocumentStore $store,
        private readonly MalwareScanner $scanner,
    ) {}

    /**
     * The notice a person has to give, and the earliest last working day if they resigned today.
     *
     * @return array{months: int, earliest: CarbonImmutable}
     */
    public function notice(User $person): array
    {
        $months = $this->rules->noticeMonths($person);

        return ['months' => $months, 'earliest' => LeaveDesk::today()->addMonthsNoOverflow($months)];
    }

    /**
     * A person resigns. A termination HR may be preparing never stands in the way, so nothing here gives it away.
     *
     * @param  array{reason_category: string, note?: string|null, requested_last_day: string}  $input
     */
    public function resign(User $person, array $input): HrSeparation
    {
        $open = HrSeparation::query()->where('user_id', $person->id)
            ->where(fn ($q) => $q->where('status', HrSeparation::ACCEPTED)
                ->orWhere(fn ($own) => $own->where('kind', HrSeparation::RESIGNATION)->whereIn('status', HrSeparation::OPEN)))
            ->first();

        if ($open !== null) {
            throw new LeaveDenied($open->isResignation()
                ? 'You have already submitted a resignation. Withdraw it first if you want to change it.'
                : 'Your resignation could not be submitted here. Please speak to HR.');
        }

        $notice = $this->notice($person);
        $today = LeaveDesk::today();

        $separation = HrSeparation::query()->create([
            'user_id' => $person->id,
            'kind' => HrSeparation::RESIGNATION,
            'status' => HrSeparation::SUBMITTED,
            'reason_category' => $input['reason_category'],
            'reason' => ($input['note'] ?? '') === '' ? null : $input['note'],
            'submitted_on' => $today->toDateString(),
            'requested_last_day' => $input['requested_last_day'],
            'notice_months' => $notice['months'],
            'earliest_last_day' => $notice['earliest']->toDateString(),
            'created_by' => $person->id,
        ]);

        $this->audit->record('hr_resignation_submitted', $person, 'hr_separation', $separation->id, null, [
            'user_id' => $person->id,
            'requested_last_day' => $separation->requested_last_day->toDateString(),
            'notice_months' => $separation->notice_months,
        ]);

        $manager = $person->reportsTo?->is_active ? $person->reportsTo : null;
        $body = 'Asks to leave on '.$separation->requested_last_day->format('j M Y').'. Notice is '.$this->months($separation->notice_months)
            .', so the earliest last day is '.$separation->earliest_last_day->format('j M Y').'.';

        $manager?->notify(new HrNotice(HrNotice::RESIGNATION_SUBMITTED, $person->name.' has resigned', $body.' Please acknowledge it.', route('hr.exits.index').'#team'));

        foreach ($this->access->hrPeople(about: $person)->whereNotIn('id', [$person->id, $manager?->id]) as $member) {
            $member->notify(new HrNotice(HrNotice::RESIGNATION_SUBMITTED, $person->name.' has resigned', $body, route('hr.exits.show', $separation)));
        }

        return $separation;
    }

    /** The person takes their resignation back, as long as HR has not accepted it. */
    public function withdraw(HrSeparation $separation, User $actor): void
    {
        if ($separation->user_id !== $actor->id || ! $separation->isResignation()) {
            throw new LeaveDenied('Only the person who resigned withdraws a resignation.');
        }

        if ($separation->isAccepted()) {
            throw new LeaveDenied('HR has accepted your resignation. Ask HR if you want it cancelled.');
        }

        if (! $separation->isPending()) {
            throw new LeaveDenied('This resignation is already closed.');
        }

        $separation->update(['status' => HrSeparation::WITHDRAWN, 'closed_by' => $actor->id, 'closed_at' => now()]);
        $this->audit->record('hr_resignation_withdrawn', $actor, 'hr_separation', $separation->id, null, ['user_id' => $separation->user_id]);

        $person = $separation->user;
        $recipients = $this->access->hrPeople(about: $person)->when($person?->reportsTo?->is_active, fn (Collection $people) => $people->push($person->reportsTo))
            ->unique('id')->where('id', '!=', $actor->id);

        foreach ($recipients as $recipient) {
            $recipient->notify(new HrNotice(HrNotice::RESIGNATION_SUBMITTED, $actor->name.' withdrew their resignation', 'Nothing more is needed.', route('hr.exits.index')));
        }
    }

    /** The manager of the person, or HR in the manager's place, may acknowledge a resignation; never the person. */
    public function canAcknowledge(User $actor, HrSeparation $separation): bool
    {
        return $separation->isResignation()
            && $separation->user_id !== $actor->id
            && $separation->user !== null
            && ($separation->user->reports_to_id === $actor->id || $this->access->managesPerson($actor, $separation->user));
    }

    public function acknowledge(HrSeparation $separation, ?string $comment, User $actor): void
    {
        if (! $this->canAcknowledge($actor, $separation)) {
            throw new LeaveDenied('Only the person\'s manager, or HR, acknowledges a resignation.');
        }

        if ($separation->status !== HrSeparation::SUBMITTED) {
            throw new LeaveDenied('This resignation is not waiting to be acknowledged.');
        }

        $separation->update([
            'status' => HrSeparation::ACKNOWLEDGED,
            'acknowledged_by' => $actor->id,
            'acknowledged_at' => now(),
            'manager_comment' => $comment === '' ? null : $comment,
        ]);
        $this->audit->record('hr_resignation_acknowledged', $actor, 'hr_separation', $separation->id, null, ['user_id' => $separation->user_id]);

        foreach ($this->access->hrPeople(about: $separation->user)->whereNotIn('id', [$actor->id, $separation->user_id]) as $member) {
            $member->notify(new HrNotice(
                HrNotice::RESIGNATION_SUBMITTED,
                $separation->user?->name.'\'s resignation was acknowledged',
                $actor->name.' acknowledged it. Agree the last working day and accept it.',
                route('hr.exits.show', $separation),
            ));
        }
    }

    /**
     * HR accepts a resignation with the agreed last working day. A day before the end of the notice period needs the
     * notice to be waived or shortened, with the reason. Notice pay is noted in days: above zero the company pays the
     * person, below zero it is notice the person did not serve.
     *
     * @param  array{last_working_day: string, notice_change?: string|null, notice_change_reason?: string|null, notice_pay_days?: int|string|null}  $input
     */
    public function accept(HrSeparation $separation, array $input, User $actor): void
    {
        $this->assertHr($actor, $separation);

        if (! $separation->isResignation() || ! $separation->isPending()) {
            throw new LeaveDenied('This resignation is not waiting to be accepted.');
        }

        if ($separation->status === HrSeparation::SUBMITTED && $separation->user?->reportsTo?->is_active) {
            throw new LeaveDenied('It is still waiting for '.$separation->user->reportsTo->name.' to acknowledge it. Acknowledge it in their place first if they cannot.');
        }

        $lastDay = CarbonImmutable::parse($input['last_working_day'])->startOfDay();
        $change = ($input['notice_change'] ?? '') === '' ? null : $input['notice_change'];
        $changeReason = trim((string) ($input['notice_change_reason'] ?? ''));

        if ($lastDay->lessThan($separation->submitted_on)) {
            throw new LeaveDenied('The last working day cannot be before the day the resignation was submitted.');
        }

        if ($separation->earliest_last_day !== null && $lastDay->lessThan($separation->earliest_last_day)) {
            if ($change === null || $changeReason === '') {
                throw new LeaveDenied('That is before the end of the notice period ('.$separation->earliest_last_day->format('j M Y').'). Say whether the notice is waived or shortened, and why.');
            }
        } else {
            $change = null;
            $changeReason = '';
        }

        DB::transaction(function () use ($separation, $lastDay, $change, $changeReason, $input, $actor): void {
            $separation->update([
                'status' => HrSeparation::ACCEPTED,
                'last_working_day' => $lastDay->toDateString(),
                'notice_change' => $change,
                'notice_change_reason' => $changeReason === '' ? null : $changeReason,
                'notice_pay_days' => (int) ($input['notice_pay_days'] ?? 0),
                'decided_by' => $actor->id,
                'decided_at' => now(),
            ]);
            $this->writeToFile($separation, $actor);
        });

        $this->audit->record('hr_resignation_accepted', $actor, 'hr_separation', $separation->id, null, [
            'user_id' => $separation->user_id,
            'last_working_day' => $lastDay->toDateString(),
            'notice_change' => $change,
            'notice_pay_days' => $separation->notice_pay_days,
        ]);

        $this->startOffboarding($separation, $actor);

        $separation->user?->notify(new HrNotice(
            HrNotice::RESIGNATION_DECIDED,
            'Your resignation is accepted',
            'Your last working day is '.$lastDay->format('j M Y').'. Your exit steps are on HR Centre.',
            route('hr.exits.index'),
        ));
    }

    /**
     * HR starts a termination, an end of contract or any other exit the person did not ask for. It needs the reason,
     * a note of the written evidence and at least one file of it, and waits for a second person's approval.
     *
     * @param  array{kind: string, reason: string, evidence_note: string, last_working_day: string, notice_pay_days?: int|string|null}  $input
     * @param  list<UploadedFile>  $evidence
     */
    public function prepare(User $person, array $input, array $evidence, User $actor): HrSeparation
    {
        if (! $this->access->manages($actor)) {
            throw new LeaveDenied('Only HR prepares a termination.');
        }

        $this->access->authorizePerson($actor, $person);

        if ($person->id === $actor->id) {
            throw new LeaveDenied('Someone else in HR, or an administrator, prepares your own exit.');
        }

        if ($input['kind'] === HrSeparation::RESIGNATION || ! array_key_exists($input['kind'], HrSeparation::KINDS)) {
            throw new LeaveDenied('Choose how the employment ends.');
        }

        if ($evidence === []) {
            throw new LeaveDenied('Attach at least one file of written evidence.');
        }

        $existing = HrSeparation::query()->where('user_id', $person->id)->whereIn('status', HrSeparation::OPEN)->first();

        if ($existing !== null) {
            throw new LeaveDenied($person->name.' already has an open '.lcfirst($existing->kindLabel()).'. Cancel it first, or work on that one.');
        }

        foreach ($evidence as $file) {
            $this->scanner->assertClean((string) $file->getRealPath());
        }

        $months = $this->rules->noticeMonths($person);
        $today = LeaveDesk::today();

        $separation = DB::transaction(function () use ($person, $input, $evidence, $actor, $months, $today): HrSeparation {
            $separation = HrSeparation::query()->create([
                'user_id' => $person->id,
                'kind' => $input['kind'],
                'status' => HrSeparation::PREPARING,
                'reason' => $input['reason'],
                'evidence_note' => $input['evidence_note'],
                'submitted_on' => $today->toDateString(),
                'notice_months' => $months,
                'earliest_last_day' => $today->addMonthsNoOverflow($months)->toDateString(),
                'last_working_day' => $input['last_working_day'],
                'notice_pay_days' => (int) ($input['notice_pay_days'] ?? 0),
                'created_by' => $actor->id,
            ]);

            foreach ($evidence as $file) {
                $this->store->storeUpload($file, 'hr_separation', $separation, $actor);
            }

            return $separation;
        });

        $this->audit->record('hr_termination_prepared', $actor, 'hr_separation', $separation->id, null, [
            'user_id' => $person->id,
            'kind' => $separation->kind,
            'last_working_day' => $separation->last_working_day->toDateString(),
            'evidence_files' => count($evidence),
        ]);

        // The approvers are told; the person and their manager are not.
        foreach ($this->approvers($separation) as $member) {
            $member->notify(new HrNotice(
                HrNotice::EXIT_APPROVAL,
                'An exit is waiting for your approval',
                $actor->name.' prepared one that needs a second person. Open it to read the reason and the evidence.',
                route('hr.exits.show', $separation),
            ));
        }

        return $separation;
    }

    /**
     * Records the end of employment of a person whose transfer to a linked install was accepted there: an accepted
     * separation of kind "transfer" with its reason, written to the employee file like any other agreed exit. A second
     * person already approved the transfer before it was sent, so this needs no further approval. Safe to run again.
     */
    public function recordTransfer(User $person, CarbonImmutable $lastDay, string $reason, ?int $preparedBy, User $approvedBy): HrSeparation
    {
        $existing = HrSeparation::query()->where('user_id', $person->id)->whereIn('status', HrSeparation::OPEN)->first();

        if ($existing !== null) {
            if ($existing->kind === HrSeparation::TRANSFER) {
                return $existing;
            }

            throw new LeaveDenied($person->name.' already has an open '.lcfirst($existing->kindLabel()).'.');
        }

        $separation = DB::transaction(function () use ($person, $lastDay, $reason, $preparedBy, $approvedBy): HrSeparation {
            $separation = HrSeparation::query()->create([
                'user_id' => $person->id,
                'kind' => HrSeparation::TRANSFER,
                'status' => HrSeparation::ACCEPTED,
                'reason_category' => 'other',
                'reason' => mb_substr($reason, 0, 300),
                'submitted_on' => LeaveDesk::today()->toDateString(),
                'notice_months' => 0,
                'earliest_last_day' => $lastDay->toDateString(),
                'last_working_day' => $lastDay->toDateString(),
                'created_by' => $preparedBy,
                'decided_by' => $approvedBy->id,
                'decided_at' => now(),
            ]);
            $this->files->save($person, [
                'left_on' => $lastDay->toDateString(),
                'exit_type' => HrSeparation::EXIT_TYPES[HrSeparation::TRANSFER],
                'exit_reason' => mb_substr($reason, 0, 190),
                'resigned_on' => null,
            ], ['left_on', 'exit_type', 'exit_reason', 'resigned_on'], $approvedBy);

            return $separation;
        });

        $this->audit->record('hr_transfer_exit_recorded', $approvedBy, 'hr_separation', $separation->id, null, [
            'user_id' => $person->id,
            'last_working_day' => $lastDay->toDateString(),
            'reason' => $reason,
        ], withoutClient: true);

        return $separation;
    }

    /** One more file of evidence, while the termination is still being prepared. */
    public function addEvidence(HrSeparation $separation, UploadedFile $file, User $actor): void
    {
        $this->assertHr($actor, $separation);

        if ($separation->isResignation() || $separation->status !== HrSeparation::PREPARING) {
            throw new LeaveDenied('Evidence is added only while a termination is being prepared.');
        }

        $this->scanner->assertClean((string) $file->getRealPath());
        $this->store->storeUpload($file, 'hr_separation', $separation, $actor);
        $this->audit->record('hr_termination_evidence_added', $actor, 'hr_separation', $separation->id, null, ['user_id' => $separation->user_id]);
    }

    /**
     * The second person on a termination: holds Manage HR (administrators do), did not prepare it, is not the person
     * concerned and is not that person's own manager.
     */
    public function canApprove(User $actor, HrSeparation $separation): bool
    {
        return $separation->user !== null
            && $this->access->managesPerson($actor, $separation->user)
            && $actor->id !== $separation->created_by
            && $actor->id !== $separation->user_id
            && $actor->id !== $separation->user?->reports_to_id;
    }

    public function approve(HrSeparation $separation, User $actor): void
    {
        if ($separation->isResignation() || $separation->status !== HrSeparation::PREPARING) {
            throw new LeaveDenied('This is not waiting for approval.');
        }

        if (! $this->access->manages($actor)) {
            throw new LeaveDenied('Only HR or an administrator approves a termination.');
        }

        $this->access->authorizePerson($actor, $separation->user()->firstOrFail());

        if ($actor->id === $separation->created_by) {
            throw new LeaveDenied('You prepared this. A second person in HR, or an administrator, approves it.');
        }

        if (! $this->canApprove($actor, $separation)) {
            throw new LeaveDenied('The person concerned and their own manager cannot approve it. Another person in HR, or an administrator, does.');
        }

        if ($separation->evidence()->doesntExist()) {
            throw new LeaveDenied('There is no written evidence on file. Attach it before this is approved.');
        }

        DB::transaction(function () use ($separation, $actor): void {
            $separation->update(['status' => HrSeparation::ACCEPTED, 'decided_by' => $actor->id, 'decided_at' => now()]);
            $this->writeToFile($separation, $actor);
        });

        $this->audit->record('hr_termination_approved', $actor, 'hr_separation', $separation->id, null, [
            'user_id' => $separation->user_id,
            'kind' => $separation->kind,
            'prepared_by' => $separation->created_by,
            'last_working_day' => $separation->last_working_day?->toDateString(),
        ]);

        if ($separation->creator !== null && $separation->creator->is_active) {
            $separation->creator->notify(new HrNotice(
                HrNotice::EXIT_APPROVAL,
                'The exit you prepared is approved',
                $actor->name.' approved it. Tell the person yourself, then start the exit checklist.',
                route('hr.exits.show', $separation),
            ));
        }
    }

    /**
     * HR cancels a separation that is still open; an accepted one comes off the employee file again. The person is
     * told only about their own resignation.
     */
    public function cancel(HrSeparation $separation, string $reason, User $actor): void
    {
        $this->assertHr($actor, $separation);

        if (! $separation->isOpen()) {
            throw new LeaveDenied('This is already closed.');
        }

        if ($separation->settlement?->isFinal()) {
            throw new LeaveDenied('Its final settlement is finalised, so it can no longer be cancelled.');
        }

        $wasAccepted = $separation->isAccepted();

        DB::transaction(function () use ($separation, $reason, $actor, $wasAccepted): void {
            $separation->update(['status' => HrSeparation::CANCELLED, 'closed_by' => $actor->id, 'closed_at' => now(), 'close_reason' => $reason]);
            $separation->settlement?->delete();

            if ($wasAccepted && $separation->user !== null) {
                $this->files->save($separation->user, ['left_on' => null, 'exit_type' => null, 'exit_reason' => null, 'resigned_on' => null],
                    ['left_on', 'exit_type', 'exit_reason', 'resigned_on'], $actor);
            }
        });

        $this->audit->record('hr_separation_cancelled', $actor, 'hr_separation', $separation->id, null, ['user_id' => $separation->user_id, 'kind' => $separation->kind, 'was_accepted' => $wasAccepted]);

        if ($separation->isResignation()) {
            $separation->user?->notify(new HrNotice(HrNotice::RESIGNATION_DECIDED, 'Your resignation was cancelled by HR', $reason, route('hr.exits.index')));
        }
    }

    /**
     * Starts the person's exit checklist if they have none, and adds the visa cancellation steps where their company
     * is in the UAE or Oman. Safe to run again: nothing is added twice.
     *
     * @return int The number of steps added.
     */
    public function startOffboarding(HrSeparation $separation, User $actor): int
    {
        $person = $separation->user;

        if ($person === null || ! $separation->isAccepted()) {
            throw new LeaveDenied('The exit checklist starts once the last working day is agreed.');
        }

        $added = 0;
        $person->unsetRelation('employeeProfile');

        if ($person->employeeTasks()->where('kind', ChecklistKind::Offboarding->value)->doesntExist()) {
            $added += $this->checklists->start($person, ChecklistKind::Offboarding, $actor);
        }

        if (in_array(strtoupper((string) $this->organisation->companyOf($person)?->country), self::VISA_COUNTRIES, true)) {
            $titles = $person->employeeTasks()->where('kind', ChecklistKind::Offboarding->value)->pluck('title')
                ->map(fn (string $title): string => mb_strtolower($title))->all();

            foreach (self::VISA_TASKS as $title) {
                if (! in_array(mb_strtolower($title), $titles, true)) {
                    $this->checklists->add($person, ChecklistKind::Offboarding, $title, null, $actor);
                    $added++;
                }
            }
        }

        return $added;
    }

    /**
     * The exit interview: when, who held it, what was said, and whether the person may be hired again.
     *
     * @param  array{interview_on: string, interviewer_id: int|string, interview_summary: string, rehire_eligible: bool|int|string}  $input
     */
    public function recordInterview(HrSeparation $separation, array $input, User $actor): void
    {
        $this->assertHr($actor, $separation);

        if (! $separation->isOpen()) {
            throw new LeaveDenied('This separation is closed.');
        }

        $rehire = (bool) $input['rehire_eligible'];
        $separation->update([
            'interview_on' => $input['interview_on'],
            'interviewer_id' => (int) $input['interviewer_id'],
            'interview_summary' => $input['interview_summary'],
            'rehire_eligible' => $rehire,
        ]);

        if ($separation->user !== null) {
            $this->files->save($separation->user, ['rehire_eligible' => $rehire], ['rehire_eligible'], $actor);
        }

        $this->audit->record('hr_exit_interview_recorded', $actor, 'hr_separation', $separation->id, null, [
            'user_id' => $separation->user_id,
            'interview_on' => $separation->interview_on?->toDateString(),
            'interviewer_id' => $separation->interviewer_id,
            'rehire_eligible' => $rehire,
        ]);
    }

    /**
     * Agreed exits whose last working day falls in the twelve months up to today, counted by reason.
     *
     * @return list<array{reason: string, count: int, share: int}>
     */
    public function exitReasons(): array
    {
        $today = LeaveDesk::today();
        $counts = HrSeparation::query()
            ->where('status', HrSeparation::ACCEPTED)
            ->whereDate('last_working_day', '>', $today->subYear()->toDateString())
            ->whereDate('last_working_day', '<=', $today->toDateString())
            ->get(['id', 'kind', 'reason_category'])
            ->countBy(fn (HrSeparation $separation): string => $separation->reasonLabel())
            ->sortDesc();
        $total = max(1, $counts->sum());

        return $counts->map(fn (int $count, string $reason): array => ['reason' => $reason, 'count' => $count, 'share' => (int) round($count * 100 / $total)])->values()->all();
    }

    /** Puts the agreed last day and the kind of exit on the employee file. The free-text reason stays here, encrypted. */
    private function writeToFile(HrSeparation $separation, User $actor): void
    {
        if ($separation->user === null) {
            return;
        }

        $this->files->save($separation->user, [
            'left_on' => $separation->last_working_day?->toDateString(),
            'exit_type' => HrSeparation::EXIT_TYPES[$separation->kind] ?? 'other',
            'exit_reason' => $separation->reasonLabel(),
            'resigned_on' => $separation->isResignation() ? $separation->submitted_on->toDateString() : null,
        ], ['left_on', 'exit_type', 'exit_reason', 'resigned_on'], $actor);
    }

    /**
     * Who is asked to approve a termination: HR who looks after the person and may approve it (not who prepared it,
     * nor the person, nor their manager); when there is none, administrators who may.
     *
     * @return Collection<int, User>
     */
    public function approvers(HrSeparation $separation): Collection
    {
        $person = $separation->user;
        $near = $this->access->hrPeople(about: $person)->filter(fn (User $member): bool => $this->canApprove($member, $separation));

        return $near->isNotEmpty() ? $near->values() : $this->access->hrPeople(true, about: $person)->filter(fn (User $member): bool => $this->canApprove($member, $separation))->values();
    }

    /** HR who looks after the person acts on their exit, never on their own. */
    private function assertHr(User $actor, HrSeparation $separation): void
    {
        if (! $this->access->manages($actor)) {
            throw new LeaveDenied('Only HR does this.');
        }

        $this->access->authorizePerson($actor, $separation->user()->firstOrFail());

        if ($separation->user_id === $actor->id) {
            throw new LeaveDenied('Someone else in HR, or an administrator, handles your own exit.');
        }
    }

    private function months(int $months): string
    {
        return $months.' '.($months === 1 ? 'month' : 'months');
    }
}
