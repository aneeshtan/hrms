<?php

namespace App\Hr\Attendance;

use App\Audit\AuditLogger;
use App\Hr\Approvals\ManagerStep;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Models\HrAttendanceExplanation;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * A person explains a day the scanner shows as absent, late, left early or missing a punch-out, and may give the
 * times they say are right. Their manager (or HR when they have none) is told and accepts or rejects it; nobody
 * decides their own. An accepted explanation shows the day as explained; the scanner's row is never changed. While the
 * manager is away their delegate decides too, and so does the person an explanation was escalated to
 * (App\Hr\Approvals\ManagerStep); overtime is not passed on this way.
 */
final class Explanations
{
    public function __construct(
        private readonly AttendanceBook $book,
        private readonly AttendanceAccess $access,
        private readonly LeaveDesk $leave,
        private readonly AuditLogger $audit,
        private readonly ManagerStep $managerStep,
    ) {}

    /**
     * @param  array{work_date: string, reason: string, corrected_in?: string|null, corrected_out?: string|null}  $input
     */
    public function explain(User $person, array $input): HrAttendanceExplanation
    {
        $date = CarbonImmutable::parse($input['work_date'])->startOfDay();

        if ($date->greaterThan($this->leave->todayFor($person))) {
            throw new LeaveDenied('You can explain a day once it has started, not ahead of time.');
        }

        $status = $this->book->on($person, $date);

        if ($status->explanation !== null && $status->explanation->status !== HrAttendanceExplanation::REJECTED) {
            throw new LeaveDenied('You already explained '.$date->format('j M Y').'.');
        }

        if (! $status->explainable()) {
            throw new LeaveDenied($date->format('j M Y').' shows as '.lcfirst($status->label()).', so there is nothing to explain.');
        }

        $in = self::time($input['corrected_in'] ?? null);
        $out = self::time($input['corrected_out'] ?? null);

        if ($in !== null && $out !== null && $out <= $in) {
            throw new LeaveDenied('The time you left must be after the time you arrived.');
        }

        $explanation = HrAttendanceExplanation::query()->create([
            'user_id' => $person->id,
            'work_date' => $date->toDateString(),
            'original_status' => $status->status,
            'reason' => $input['reason'],
            'corrected_in' => $in,
            'corrected_out' => $out,
            'status' => HrAttendanceExplanation::PENDING,
        ]);

        $this->audit->record('hr_attendance_explained', $person, 'hr_attendance_explanation', $explanation->id, null, $this->facts($explanation));

        foreach ($this->managerStep->withDelegates($this->leave->deciders($person), $person) as $decider) {
            $decider->notify(new HrNotice(
                HrNotice::ATTENDANCE_EXPLAIN_REQUESTED,
                'Attendance explained by '.$person->name,
                $date->format('l j M Y').', '.lcfirst(DayStatus::STATUSES[$status->status]['label']).'. Accept or reject it on Attendance.',
                route('hr.attendance.index').'#explanations',
            ));
        }

        return $explanation;
    }

    /** The person's manager or their HR, the manager's delegate, or the person it was escalated to; never their own. */
    public function canDecide(User $actor, HrAttendanceExplanation $explanation): bool
    {
        $person = $explanation->user;

        return $person !== null && ($this->access->canDecide($actor, $person) || $this->managerStep->actsAsManager($actor, $person, ManagerStep::EXPLANATION, $explanation->id));
    }

    public function decide(HrAttendanceExplanation $explanation, User $actor, bool $accept, ?string $note = null): HrAttendanceExplanation
    {
        $person = $explanation->user;

        if ($person === null || ! $this->canDecide($actor, $explanation)) {
            throw new LeaveDenied('Only the person\'s manager or HR decides an explanation, and never their own.');
        }

        if ($explanation->status !== HrAttendanceExplanation::PENDING) {
            throw new LeaveDenied('This explanation was already '.strtolower(HrAttendanceExplanation::STATUSES[$explanation->status] ?? $explanation->status).'.');
        }

        $via = $person->reports_to_id === $actor->id ? null : $this->managerStep->standIn($actor, $person, ManagerStep::EXPLANATION, $explanation->id);
        $onBehalfName = $via === null || $person->reports_to_id === null ? null : User::query()->whereKey($person->reports_to_id)->value('name');

        if ($via !== null) {
            $this->managerStep->record(ManagerStep::EXPLANATION, $explanation->id, $actor, $via, $person->reports_to_id);
        }

        $before = $this->facts($explanation);
        $explanation->update([
            'status' => $accept ? HrAttendanceExplanation::ACCEPTED : HrAttendanceExplanation::REJECTED,
            'decided_by' => $actor->id,
            'decided_at' => now(),
            'decision_note' => $note,
        ]);

        $this->audit->record('hr_attendance_explanation_'.($accept ? 'accepted' : 'rejected'), $actor, 'hr_attendance_explanation', $explanation->id, $before, $this->facts($explanation) + ($via === null ? [] : ['via' => $via, 'on_behalf_of' => $person->reports_to_id]));

        $person->notify(new HrNotice(
            HrNotice::ATTENDANCE_EXPLAIN_DECIDED,
            'Attendance explanation '.($accept ? 'accepted' : 'rejected'),
            $explanation->work_date->format('l j M Y').', '.($accept ? 'accepted' : 'rejected').' by '.$actor->name.ManagerStep::phrase($via, $onBehalfName).($note ? ': '.$note : '.'),
            route('hr.attendance.index').'#my-month',
        ));

        return $explanation;
    }

    /**
     * Explanations waiting for this person's decision: their direct reports', those of the people they do HR for,
     * those of a manager who named them their delegate and those escalated to them. Never their own.
     *
     * @return Collection<int, HrAttendanceExplanation>
     */
    public function waitingFor(User $viewer): Collection
    {
        $delegators = array_values(array_diff($this->managerStep->managerIdsFor($viewer), [$viewer->id]));
        $escalated = $this->managerStep->escalatedIds($viewer, ManagerStep::EXPLANATION);

        return HrAttendanceExplanation::query()
            ->where('status', HrAttendanceExplanation::PENDING)
            ->where('user_id', '!=', $viewer->id)
            ->when(! $this->access->managed($viewer)->isAll(), fn ($query) => $query->where(fn ($mine) => $this->access->constrainDecidable($viewer, $mine)
                ->when($delegators !== [], fn ($or) => $or->orWhereIn('user_id', User::query()->whereIn('reports_to_id', $delegators)->select('id')))
                ->when($escalated !== [], fn ($or) => $or->orWhereIn('id', $escalated))))
            ->with('user:id,name,reports_to_id')
            ->orderBy('work_date')
            ->get();
    }

    /**
     * A person's own explanations, newest first.
     *
     * @return Collection<int, HrAttendanceExplanation>
     */
    public function mine(User $person): Collection
    {
        return HrAttendanceExplanation::query()->where('user_id', $person->id)->with('decider:id,name')->latest('work_date')->latest('id')->limit(20)->get();
    }

    private static function time(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : substr($value, 0, 5).':00';
    }

    /** @return array<string, mixed> */
    private function facts(HrAttendanceExplanation $explanation): array
    {
        return [
            'user_id' => $explanation->user_id,
            'work_date' => $explanation->work_date->toDateString(),
            'original_status' => $explanation->original_status,
            'corrected_in' => $explanation->corrected_in,
            'corrected_out' => $explanation->corrected_out,
            'status' => $explanation->status,
        ];
    }
}
