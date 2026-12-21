<?php

namespace App\Hr\Approvals;

use App\Audit\AuditLogger;
use App\Hr\LeaveDenied;
use App\Hr\LeaveRules\RulesAccess;
use App\Models\HrCompany;
use App\Models\User;
use App\Settings\SettingsStore;
use App\Team\Departments;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * How approvals run, per company, kept in the settings table under `hr_approvals`. Three parts, each set for the whole
 * group (the default) or for a company, which its branches follow unless they have their own:
 *
 * - `leave`: the steps a leave request goes through, from a fixed set of step types, each optionally only for requests
 *   longer than a number of days. Not set means today's rule: the line manager decides, or HR when there is none, and
 *   HR may always decide for the people they look after.
 * - `trips`: when the department head approves a trip after the manager. Not set means today's rule: when it is abroad
 *   or the class asked for is above the policy; HR may also make it every trip, or also every trip whose cash advance
 *   is above an amount in US dollars.
 * - `escalation`: for manager-step approvals, remind after N working days and escalate after M working days to the
 *   manager's manager, the department head or HR. Not set means off.
 *
 * HR for the whole group changes the group default; HR who look after a company and all its branches change that
 * company's (RulesAccess::managesWholeCompany), never another company's.
 */
final class ApprovalSettings
{
    public const SETTING = 'hr_approvals';

    public const LEAVE = 'leave';

    public const TRIPS = 'trips';

    public const ESCALATION = 'escalation';

    public const SECTIONS = [self::LEAVE, self::TRIPS, self::ESCALATION];

    public const LINE_MANAGER = 'line_manager';

    public const MANAGERS_MANAGER = 'managers_manager';

    public const DEPARTMENT_HEAD = 'department_head';

    public const HR = 'hr';

    public const PERSON = 'person';

    /** The step types a leave chain is built from. */
    public const STEP_TYPES = [
        self::LINE_MANAGER => 'Line manager',
        self::MANAGERS_MANAGER => 'Manager\'s manager',
        self::DEPARTMENT_HEAD => 'Department head',
        self::HR => 'HR for the person',
        self::PERSON => 'A named person',
    ];

    /** Who an item is escalated to. */
    public const TARGETS = [
        self::MANAGERS_MANAGER => 'The manager\'s manager',
        self::DEPARTMENT_HEAD => 'The department head',
        self::HR => 'HR for the person',
    ];

    public const TRIP_HEAD_DEFAULT = 'default';

    public const TRIP_HEAD_ALWAYS = 'always';

    public const TRIP_HEAD_OVER = 'over';

    public const TRIP_HEAD_MODES = [
        self::TRIP_HEAD_DEFAULT => 'When the trip is abroad or the class is above the policy (standard)',
        self::TRIP_HEAD_OVER => 'Also when the cash advance asked for is above an amount',
        self::TRIP_HEAD_ALWAYS => 'Every trip',
    ];

    /** The most steps a leave chain may have. */
    public const MAX_STEPS = 5;

    /** @var array{group?: array<string, mixed>, companies?: array<int|string, array<string, mixed>>}|null */
    private ?array $stored = null;

    /** @var array<int, int|null>|null Each company's parent. */
    private ?array $parents = null;

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly AuditLogger $audit,
    ) {}

    public function forget(): void
    {
        $this->stored = null;
        $this->parents = null;
    }

    /**
     * What is set at one level: the group (no company) or a company. A missing part follows the level above.
     *
     * @return array<string, array<string, mixed>|null>
     */
    public function own(?int $companyId): array
    {
        $stored = $this->stored();
        $level = $companyId === null ? ($stored['group'] ?? []) : ($stored['companies'][$companyId] ?? []);

        return array_combine(self::SECTIONS, array_map(fn (string $section): ?array => $level[$section] ?? null, self::SECTIONS));
    }

    /**
     * A part as it applies to a company: its own, else that of the company above it, else the group default; null
     * when nobody set it, which means today's behaviour.
     *
     * @return array<string, mixed>|null
     */
    public function effective(?int $companyId, string $section): ?array
    {
        $stored = $this->stored();
        $seen = [];

        for ($id = $companyId; $id !== null && ! isset($seen[$id]); $id = $this->parents()[$id] ?? null) {
            $seen[$id] = true;

            if (isset($stored['companies'][$id][$section])) {
                return $stored['companies'][$id][$section];
            }
        }

        return $stored['group'][$section] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function forPerson(User $person, string $section): ?array
    {
        return $this->effective($person->employeeProfile?->company_id, $section);
    }

    /**
     * The leave steps that apply to the person's company, or null for today's rule.
     *
     * @return list<array{type: string, person_id: int|null, over_days: float|null}>|null
     */
    public function leaveSteps(User $person): ?array
    {
        $steps = $this->forPerson($person, self::LEAVE)['steps'] ?? null;

        return is_array($steps) && $steps !== [] ? array_values($steps) : null;
    }

    /** @return array{mode: string, over_usd: float|null} */
    public function tripHead(User $person): array
    {
        $trips = $this->forPerson($person, self::TRIPS) ?? [];

        return ['mode' => (string) ($trips['head'] ?? self::TRIP_HEAD_DEFAULT), 'over_usd' => isset($trips['over_usd']) ? (float) $trips['over_usd'] : null];
    }

    /** @return array{remind_after: int|null, escalate_after: int|null, target: string}|null */
    public function escalation(User $person): ?array
    {
        $escalation = $this->forPerson($person, self::ESCALATION);

        if ($escalation === null || (($escalation['remind_after'] ?? null) === null && ($escalation['escalate_after'] ?? null) === null)) {
            return null;
        }

        return [
            'remind_after' => isset($escalation['remind_after']) ? (int) $escalation['remind_after'] : null,
            'escalate_after' => isset($escalation['escalate_after']) ? (int) $escalation['escalate_after'] : null,
            'target' => (string) ($escalation['target'] ?? self::HR),
        ];
    }

    /** May change the settings of this level: HR for the whole group for the default, HR for the whole company for a company. */
    public function mayChange(User $actor, ?int $companyId): bool
    {
        return app(RulesAccess::class)->canChangeRule($actor, null, $companyId);
    }

    /**
     * Saves one part for the group (no company) or a company. Null clears it: the level then follows the one above.
     *
     * @param  array<string, mixed>|null  $value
     *
     * @throws AuthorizationException when the actor may not change this level
     * @throws LeaveDenied when the value breaks a rule
     */
    public function save(?int $companyId, string $section, ?array $value, User $actor): void
    {
        if (! $this->mayChange($actor, $companyId)) {
            throw new AuthorizationException($companyId === null ? 'Only HR for the whole group changes the group default.' : 'That company is outside the people you look after in full.');
        }

        if ($companyId !== null && ! HrCompany::query()->whereKey($companyId)->exists()) {
            throw new LeaveDenied('That company no longer exists.');
        }

        $value = $value === null ? null : match ($section) {
            self::LEAVE => $this->normalLeave($value),
            self::TRIPS => $this->normalTrips($value),
            self::ESCALATION => $this->normalEscalation($value),
            default => throw new LeaveDenied('Unknown setting.'),
        };

        $this->forget();
        $stored = $this->stored();
        $before = $companyId === null ? ($stored['group'][$section] ?? null) : ($stored['companies'][$companyId][$section] ?? null);

        if ($companyId === null) {
            $stored['group'][$section] = $value;
            $stored['group'] = array_filter($stored['group'], fn ($part): bool => $part !== null);
        } else {
            $stored['companies'][$companyId][$section] = $value;
            $stored['companies'][$companyId] = array_filter($stored['companies'][$companyId], fn ($part): bool => $part !== null);

            if ($stored['companies'][$companyId] === []) {
                unset($stored['companies'][$companyId]);
            }
        }

        $this->settings->set(self::SETTING, $stored, $actor);
        $this->forget();
        $this->audit->record('hr_approvals_saved', $actor, 'setting', self::SETTING, ['company_id' => $companyId, $section => $before], ['company_id' => $companyId, $section => $value]);
    }

    /**
     * Leave steps as saved. A single line-manager step with no condition is today's rule, so it is kept as "not set".
     *
     * @param  array<string, mixed>  $value
     * @return array{steps: list<array{type: string, person_id: int|null, over_days: float|null}>}|null
     */
    private function normalLeave(array $value): ?array
    {
        $steps = [];

        foreach (array_values((array) ($value['steps'] ?? [])) as $step) {
            $type = (string) ($step['type'] ?? '');

            if ($type === '') {
                continue;
            }

            if (! isset(self::STEP_TYPES[$type])) {
                throw new LeaveDenied('Choose each step from the list.');
            }

            $personId = $type === self::PERSON ? (int) ($step['person_id'] ?? 0) : null;

            if ($type === self::PERSON && ! Departments::staff(User::query())->whereKey($personId)->exists()) {
                throw new LeaveDenied('A step for a named person needs an active member of staff.');
            }

            $over = ($step['over_days'] ?? '') === '' || $step['over_days'] === null ? null : (float) $step['over_days'];

            if ($over !== null && ($over < 0 || $over > 365)) {
                throw new LeaveDenied('The number of days for a step is between 0 and 365.');
            }

            $steps[] = ['type' => $type, 'person_id' => $personId, 'over_days' => $over];
        }

        if (count($steps) > self::MAX_STEPS) {
            throw new LeaveDenied('A leave request goes through at most '.self::MAX_STEPS.' steps.');
        }

        if ($steps === [] || ($steps === [['type' => self::LINE_MANAGER, 'person_id' => null, 'over_days' => null]])) {
            return null;
        }

        if (collect($steps)->every(fn (array $step): bool => $step['over_days'] !== null)) {
            throw new LeaveDenied('At least one step must apply to every request: leave its number of days empty.');
        }

        return ['steps' => $steps];
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array{head: string, over_usd: float|null}|null
     */
    private function normalTrips(array $value): ?array
    {
        $head = (string) ($value['head'] ?? self::TRIP_HEAD_DEFAULT);

        if (! isset(self::TRIP_HEAD_MODES[$head])) {
            throw new LeaveDenied('Choose when the department head approves a trip.');
        }

        if ($head === self::TRIP_HEAD_DEFAULT) {
            return null;
        }

        $over = ($value['over_usd'] ?? '') === '' ? null : (float) $value['over_usd'];

        if ($head === self::TRIP_HEAD_OVER && ($over === null || $over < 0)) {
            throw new LeaveDenied('Give the cash advance, in US dollars, above which the department head approves.');
        }

        return ['head' => $head, 'over_usd' => $head === self::TRIP_HEAD_OVER ? $over : null];
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array{remind_after: int|null, escalate_after: int|null, target: string}|null
     */
    private function normalEscalation(array $value): ?array
    {
        $remind = ($value['remind_after'] ?? '') === '' || $value['remind_after'] === null ? null : (int) $value['remind_after'];
        $escalate = ($value['escalate_after'] ?? '') === '' || $value['escalate_after'] === null ? null : (int) $value['escalate_after'];
        $target = (string) ($value['target'] ?? self::HR);

        foreach ([$remind, $escalate] as $days) {
            if ($days !== null && ($days < 1 || $days > 60)) {
                throw new LeaveDenied('Reminders and escalations are set in working days, from 1 to 60.');
            }
        }

        if (! isset(self::TARGETS[$target])) {
            throw new LeaveDenied('Choose who an item is escalated to.');
        }

        if ($remind !== null && $escalate !== null && $escalate <= $remind) {
            throw new LeaveDenied('Escalate later than the reminder: after more working days.');
        }

        if ($remind === null && $escalate === null) {
            return ['remind_after' => null, 'escalate_after' => null, 'target' => $target];
        }

        return ['remind_after' => $remind, 'escalate_after' => $escalate, 'target' => $target];
    }

    /** @return array{group?: array<string, mixed>, companies?: array<int|string, array<string, mixed>>} */
    private function stored(): array
    {
        return $this->stored ??= (array) $this->settings->get(self::SETTING, []);
    }

    /** @return array<int, int|null> */
    private function parents(): array
    {
        return $this->parents ??= HrCompany::query()->pluck('parent_id', 'id')->map(fn ($parent): ?int => $parent === null ? null : (int) $parent)->all();
    }
}
