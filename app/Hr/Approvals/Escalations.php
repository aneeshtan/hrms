<?php

namespace App\Hr\Approvals;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDesk;
use App\Hr\LeaveRules\LeaveCalendar;
use App\Hr\LeaveStatus;
use App\Models\HrApprovalEscalation;
use App\Models\HrAttendanceExplanation;
use App\Models\HrExpenseClaim;
use App\Models\HrLeaveApprovalStep;
use App\Models\HrTravelRequest;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Settings\SettingsStore;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Reminders and escalations for items waiting at a manager step: leave requests (at the line manager's step), trips
 * and expense claims waiting for the manager, and attendance explanations. Off unless HR set them for the person's
 * company (ApprovalSettings::escalation).
 *
 * Time is counted in the person's working days (their company's working week and confirmed holidays, as leave is),
 * from the day after the item started to wait up to today. After the reminder's number of days the manager and their
 * delegates are reminded once; after the escalation's number the item is escalated once to the manager's manager, the
 * department head or HR (HR when the one chosen does not exist), who may then decide it as well, exactly as a
 * delegate may (ManagerStep). An item waiting for HR because the person has no manager is neither reminded nor
 * escalated: it is not at a manager step.
 */
final class Escalations
{
    public function __construct(
        private readonly ApprovalSettings $settings,
        private readonly LeaveCalendar $calendar,
        private readonly Delegations $delegations,
        private readonly LeaveChain $chain,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Sends the reminders and escalations that are due today.
     *
     * @return array{reminded: int, escalated: int}
     */
    public function run(?CarbonImmutable $today = null): array
    {
        $today ??= LeaveDesk::today();
        $counts = ['reminded' => 0, 'escalated' => 0];

        if ($this->nothingSet()) {
            return $counts;
        }

        $this->settings->forget();
        $this->calendar->forget();

        $this->sweep(LeaveRequest::query()->where('status', LeaveStatus::Pending->value), ManagerStep::LEAVE, $today, $counts,
            function (LeaveRequest $leave): ?array {
                $step = $this->chain->current($leave);

                if ($step !== null) {
                    if ($step->type !== ApprovalSettings::LINE_MANAGER || $step->approver_id === null) {
                        return null;
                    }

                    $before = $step->position === 1 ? null : HrLeaveApprovalStep::query()->where('leave_request_id', $leave->id)
                        ->where('position', '<', $step->position)->max('decided_at');

                    return [$step->approver_id, $before === null ? $leave->created_at : CarbonImmutable::parse($before)];
                }

                return [$leave->user?->reports_to_id, $leave->created_at];
            });

        $this->sweep(HrTravelRequest::query()->where('status', HrTravelRequest::WAITING_MANAGER), ManagerStep::TRIP, $today, $counts,
            fn (HrTravelRequest $trip): array => [$trip->user?->reports_to_id, $trip->submitted_at ?? $trip->created_at]);

        $this->sweep(HrExpenseClaim::query()->where('status', HrExpenseClaim::WAITING_MANAGER), ManagerStep::CLAIM, $today, $counts,
            fn (HrExpenseClaim $claim): array => [$claim->user?->reports_to_id, $claim->submitted_at ?? $claim->created_at]);

        $this->sweep(HrAttendanceExplanation::query()->where('status', HrAttendanceExplanation::PENDING), ManagerStep::EXPLANATION, $today, $counts,
            fn (HrAttendanceExplanation $explanation): array => [$explanation->user?->reports_to_id, $explanation->created_at]);

        return $counts;
    }

    /** Whether no company and no group default has reminders or escalations on, so there is nothing to look at. */
    private function nothingSet(): bool
    {
        $stored = (array) app(SettingsStore::class)->get(ApprovalSettings::SETTING, []);
        $levels = [$stored['group'] ?? [], ...array_values($stored['companies'] ?? [])];

        foreach ($levels as $level) {
            $escalation = $level[ApprovalSettings::ESCALATION] ?? null;

            if (($escalation['remind_after'] ?? null) !== null || ($escalation['escalate_after'] ?? null) !== null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Goes through one kind of waiting item, a few hundred at a time, people loaded with each batch.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $items
     * @param  array{reminded: int, escalated: int}  $counts
     * @param  callable(TModel): (array{0: int|null, 1: CarbonInterface|null}|null)  $waitingFor  The approver and since when it waits for them.
     */
    private function sweep(Builder $items, string $subject, CarbonImmutable $today, array &$counts, callable $waitingFor): void
    {
        $items->whereHas('user', fn (Builder $person) => $person->where('is_active', true)->whereNotNull('reports_to_id'))
            ->with('user.employeeProfile', 'user.reportsTo')
            ->chunkById(200, function (Collection $batch) use ($subject, $today, &$counts, $waitingFor): void {
                $marks = HrApprovalEscalation::query()->where('subject_type', $subject)->where('step', ManagerStep::STEP)
                    ->whereIn('subject_id', $batch->modelKeys())->get()->keyBy('subject_id');

                foreach ($batch as $item) {
                    $this->consider($item, $subject, $today, $counts, $waitingFor($item), $marks->get($item->getKey()));
                }
            });
    }

    /**
     * @param  array{reminded: int, escalated: int}  $counts
     * @param  array{0: int|null, 1: CarbonInterface|null}|null  $waiting
     */
    private function consider(Model $item, string $subject, CarbonImmutable $today, array &$counts, ?array $waiting, ?HrApprovalEscalation $mark): void
    {
        /** @var User|null $person */
        $person = $item->getRelation('user');
        [$approverId, $since] = $waiting ?? [null, null];

        if ($person === null || $approverId === null || $approverId === $person->id || $since === null || ($mark?->escalated_at !== null)) {
            return;
        }

        $approver = User::query()->whereKey($approverId)->where('is_active', true)->first();
        $rules = $this->settings->escalation($person);

        if ($approver === null || $rules === null) {
            return;
        }

        $elapsed = $this->workingDaysSince($person, CarbonImmutable::parse($since->toDateString()), $today);
        $mark ??= new HrApprovalEscalation(['subject_type' => $subject, 'subject_id' => $item->getKey(), 'step' => ManagerStep::STEP]);
        [$label, $url] = $this->describe($item, $subject, $person);

        if ($rules['escalate_after'] !== null && $elapsed >= $rules['escalate_after']) {
            $this->escalate($mark, $person, $approver, $rules['target'], $label, $url, $elapsed);
            $counts['escalated']++;

            return;
        }

        if ($rules['remind_after'] !== null && $elapsed >= $rules['remind_after'] && $mark->reminded_at === null) {
            $mark->reminded_at = now();
            $mark->save();

            foreach ($this->withDelegates($approver) as $decider) {
                $decider->notify(new HrNotice(
                    HrNotice::APPROVAL_REMINDER,
                    $label.' waiting for your decision',
                    'It has waited '.$elapsed.' working day'.($elapsed === 1 ? '' : 's').'. Approve or decline it'.($rules['escalate_after'] !== null ? ': after '.$rules['escalate_after'].' working days it is escalated.' : '.'),
                    $url,
                ));
            }

            $counts['reminded']++;
        }
    }

    /** Escalates the item: records whom to, tells them, and tells the manager. */
    private function escalate(HrApprovalEscalation $mark, User $person, User $approver, string $target, string $label, string $url, int $elapsed): void
    {
        $to = $this->targetFor($target, $person, $approver);
        $mark->fill(['escalated_at' => now(), 'target' => $to === null ? ApprovalSettings::HR : $target, 'target_id' => $to?->id])->save();

        $this->audit->record('hr_approval_escalated', null, 'hr_approval_escalation', $mark->id, null, [
            'subject_type' => $mark->subject_type, 'subject_id' => $mark->subject_id, 'target' => $mark->target, 'target_id' => $mark->target_id, 'working_days' => $elapsed,
        ]);

        $targets = $to !== null ? collect([$to]) : app(HrAccess::class)->hrPeople(about: $person)->reject(fn (User $user): bool => in_array($user->id, [$person->id, $approver->id], true))->values();

        foreach ($targets as $member) {
            $member->notify(new HrNotice(
                HrNotice::APPROVAL_ESCALATED,
                $label.' escalated to you',
                'It waited '.$elapsed.' working days for '.$approver->name.'. You may approve or decline it now.',
                $url,
            ));
        }

        foreach ($this->withDelegates($approver) as $decider) {
            $decider->notify(new HrNotice(
                HrNotice::APPROVAL_ESCALATED,
                $label.' was escalated',
                'It waited '.$elapsed.' working days, so it was escalated to '.($to?->name ?? 'HR').'. You may still decide it.',
                $url,
            ));
        }
    }

    /** Whom the item goes to: the manager's manager or the department head as chosen, else HR (null). */
    private function targetFor(string $target, User $person, User $approver): ?User
    {
        $candidate = match ($target) {
            ApprovalSettings::MANAGERS_MANAGER => $approver->reportsTo,
            ApprovalSettings::DEPARTMENT_HEAD => ($head = $this->chain->headOf($person)) === null ? null : User::query()->find($head),
            default => null,
        };

        return $candidate !== null && $candidate->is_active && ! in_array($candidate->id, [$person->id, $approver->id], true) ? $candidate : null;
    }

    /** The person's working days from the day after $since up to $today. */
    public function workingDaysSince(User $person, CarbonImmutable $since, CarbonImmutable $today): int
    {
        $from = $since->addDay();

        return $from->greaterThan($today) ? 0 : (int) $this->calendar->days($person, $from, $today, false, 'working');
    }

    /** @return Collection<int, User> */
    private function withDelegates(User $approver): Collection
    {
        return collect([$approver])->concat($this->delegations->delegatesOf($approver->id))->unique('id')->values();
    }

    /** @return array{0: string, 1: string} The item's name in a notice and where it is decided. */
    private function describe(Model $item, string $subject, User $person): array
    {
        return match ($subject) {
            ManagerStep::LEAVE => ['Leave request from '.$person->name, route('hr.index').'#decide'],
            ManagerStep::TRIP => ['Trip of '.$person->name.' to '.$item->getAttribute('city'), route('hr.travel.index').'#to-approve'],
            ManagerStep::CLAIM => ['Expense claim of '.$person->name, route('hr.travel.claims.show', $item->getKey())],
            default => ['Attendance explanation of '.$person->name, route('hr.index').'#standing-in'],
        };
    }
}
