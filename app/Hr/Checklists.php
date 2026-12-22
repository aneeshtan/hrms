<?php

namespace App\Hr;

use App\Audit\AuditLogger;
use App\Hr\Approvals\LeaveCover;
use App\Models\EmployeeTask;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Settings\SettingsStore;

/**
 * Onboarding and exit checklists. HR starts one for a person from the template kept in the settings table under
 * `hr_checklists`; each step belongs to HR unless its template line starts with "Manager:" or "Employee:", and HR can
 * hand any step to someone else (IT, Finance). The owner of a step, or HR for the person, ticks it off. The templates
 * apply to the whole group, so only HR for the whole group changes them.
 */
final class Checklists
{
    public const SETTING = 'hr_checklists';

    /** Days after joining by which onboarding should be finished. */
    public const ONBOARDING_DAYS = 14;

    /** Days allowed for an exit when no last working day is recorded. */
    public const OFFBOARDING_DAYS = 30;

    public const MAX_STEPS = 30;

    public const DEFAULTS = [
        'onboarding' => [
            'Signed offer letter and contract on file',
            'Passport, visa and Emirates ID recorded with their expiry dates',
            'Visa and medical insurance arranged',
            'Issue the laptop, phone and access card on Organisation, Assets; email account and system access ready',
            'Bank details given to Finance',
            'Manager: Day-1 plan and introductions',
            'Manager: Goals set for the probation period',
            'Employee: Read and sign the company policies',
            'Employee: Add your emergency contact on HR Centre',
        ],
        'offboarding' => [
            'Resignation or termination letter on file',
            'Manager: Hand-over of work agreed',
            'Manager: Customers and open jobs given to a successor',
            'Company assets returned or written off (the exit page lists what is still out)',
            'Advances and expenses cleared, final settlement calculated',
            'Visa and labour card cancellation',
            'Exit interview held and the reason recorded',
            'Account disabled on the Staff accounts page on the last working day',
            'Experience letter issued',
        ],
    ];

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
    ) {}

    /** @return array{onboarding: list<string>, offboarding: list<string>} */
    public function templates(): array
    {
        $saved = (array) $this->settings->get(self::SETTING, []);

        return [
            'onboarding' => array_values((array) ($saved['onboarding'] ?? self::DEFAULTS['onboarding'])),
            'offboarding' => array_values((array) ($saved['offboarding'] ?? self::DEFAULTS['offboarding'])),
        ];
    }

    /** One step per line; blank lines are dropped. */
    public function saveTemplates(string $onboarding, string $offboarding, User $actor): void
    {
        $this->access->authorizeGroup($actor);
        $lines = fn (string $text): array => array_slice(array_values(array_filter(array_map(
            fn (string $line): string => mb_substr(trim($line), 0, 200),
            preg_split('/\R/', $text) ?: [],
        ), fn (string $line): bool => $line !== '')), 0, self::MAX_STEPS);

        $this->settings->set(self::SETTING, ['onboarding' => $lines($onboarding), 'offboarding' => $lines($offboarding)], $actor);
    }

    /** Creates the person's checklist from the template and tells each owner once. */
    public function start(User $person, ChecklistKind $kind, User $actor): int
    {
        if ($person->employeeTasks()->where('kind', $kind->value)->exists()) {
            throw new LeaveDenied($person->name.' already has '.($kind === ChecklistKind::Onboarding ? 'an onboarding' : 'an exit').' checklist.');
        }

        $profile = $person->employeeProfile;
        $today = LeaveDesk::today();
        $due = $kind === ChecklistKind::Onboarding
            ? ($profile?->joined_on ?? $today)->addDays(self::ONBOARDING_DAYS)
            : ($profile?->left_on ?? $today->addDays(self::OFFBOARDING_DAYS));
        $manager = $person->reportsTo?->is_active ? $person->reportsTo : null;
        $owners = [];

        foreach ($this->templates()[$kind->value] as $position => $line) {
            $assignee = null;
            $title = $line;

            if (preg_match('/^(manager|employee)\s*:\s*(.+)$/iu', $line, $match) === 1) {
                $title = $match[2];
                $assignee = strtolower($match[1]) === 'manager' ? $manager : $person;
            }

            $person->employeeTasks()->create([
                'kind' => $kind,
                'title' => $title,
                'assignee_id' => $assignee?->id,
                'due_on' => $due->toDateString(),
                'created_by' => $actor->id,
                'sort_order' => $position,
            ]);

            if ($assignee !== null && $assignee->id !== $actor->id) {
                $owners[$assignee->id] = [$assignee, ($owners[$assignee->id][1] ?? 0) + 1];
            }
        }

        foreach ($owners as [$owner, $count]) {
            $owner->notify($this->notice($person, $owner, $kind, $count.' step'.($count === 1 ? '' : 's').' for you, due by '.$due->format('j M Y').'.'));
        }

        $this->audit->record('employee_checklist_started', $actor, 'user', $person->id, null, ['kind' => $kind->value, 'due_on' => $due->toDateString()]);

        return $person->employeeTasks()->where('kind', $kind->value)->count();
    }

    public function add(User $person, ChecklistKind $kind, string $title, ?User $assignee, User $actor): EmployeeTask
    {
        $last = $person->employeeTasks()->where('kind', $kind->value)->orderByDesc('sort_order')->first();
        $task = $person->employeeTasks()->create([
            'kind' => $kind,
            'title' => $title,
            'assignee_id' => $assignee?->id,
            'due_on' => $last?->due_on?->toDateString() ?? LeaveDesk::today()->addDays(self::ONBOARDING_DAYS)->toDateString(),
            'created_by' => $actor->id,
            'sort_order' => ($last?->sort_order ?? -1) + 1,
        ]);

        if ($assignee !== null && $assignee->id !== $actor->id) {
            $assignee->notify($this->notice($person, $assignee, $kind, $title));
        }

        return $task;
    }

    /** Hands a step to someone else; null gives it back to HR. */
    public function assign(EmployeeTask $task, ?User $assignee, User $actor): void
    {
        if ($task->assignee_id === $assignee?->id) {
            return;
        }

        $task->update(['assignee_id' => $assignee?->id]);

        if ($assignee !== null && $assignee->id !== $actor->id && ! $task->isDone() && $task->user !== null) {
            $assignee->notify($this->notice($task->user, $assignee, $task->kind, $task->title));
        }
    }

    /** The owner of the step, or HR for the person the checklist is about. */
    public function canTick(User $actor, EmployeeTask $task): bool
    {
        return $task->assignee_id === $actor->id
            || ($task->assignee_id !== null && in_array($task->assignee_id, app(LeaveCover::class)->coveredIdsFor($actor), true))
            || ($task->user !== null && $this->access->managesPerson($actor, $task->user));
    }

    public function setDone(EmployeeTask $task, bool $done, User $actor): void
    {
        if (! $this->canTick($actor, $task)) {
            throw new LeaveDenied('Only the owner of this step, or HR, ticks it off.');
        }

        $task->update(['done_at' => $done ? now() : null, 'done_by' => $done ? $actor->id : null]);
        $this->audit->record($done ? 'employee_task_done' : 'employee_task_reopened', $actor, 'user', $task->user_id, null, [
            'kind' => $task->kind->value,
            'title' => $task->title,
        ]);
    }

    private function notice(User $person, User $owner, ChecklistKind $kind, string $body): HrNotice
    {
        $own = $owner->id === $person->id;

        return new HrNotice(
            HrNotice::TASK_ASSIGNED,
            $own ? 'Your '.strtolower($kind->label()).' checklist' : $kind->label().' of '.$person->name,
            $body,
            route('hr.index').'#tasks',
        );
    }
}
