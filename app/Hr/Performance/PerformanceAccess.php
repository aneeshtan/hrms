<?php

namespace App\Hr\Performance;

use App\Hr\HrAccess;
use App\Models\Department;
use App\Models\HrAppraisal;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Who sees and acts on an appraisal. The person, their manager (users.reports_to_id), the manager's manager (second
 * level), the head of the person's department and the HR people who look after the person see it. Nobody else does,
 * and nobody rates or calibrates themselves. A country or general manager with a viewer grant reads only where each
 * of their people stands and their final rating, from the lists, never the appraisal itself.
 */
final class PerformanceAccess
{
    public const LEVELS = ['rm' => 'Manager', 'second' => 'Second-level manager', 'hod' => 'Head of department', 'hr' => 'HR (Total Rewards)'];

    /** The calibration level of an appraisal HR closed without a rating: it gets no final rating when the cycle closes. */
    public const CLOSED_WITHOUT_RATING = 'closed';

    /** @var array<int, array{manager: User|null, second: User|null, hod: User|null}> */
    private array $chains = [];

    public function __construct(private readonly HrAccess $access) {}

    /** Does HR work for somebody. Use managesPerson before acting on an appraisal. */
    public function manages(User $actor): bool
    {
        return $this->access->manages($actor);
    }

    /** Does HR work for this person: the HR level of their appraisal. */
    public function managesPerson(User $actor, User $person): bool
    {
        return $this->access->managesPerson($actor, $person);
    }

    /**
     * Works out the chains of many people at once: the managers, second-level managers and department heads in three
     * queries, whatever the number of people, so lists and calibration do not ask once per appraisal.
     *
     * @param  iterable<User>  $people
     */
    public function preloadChains(iterable $people): void
    {
        $people = collect($people)->reject(fn (User $person): bool => isset($this->chains[$person->id]))->keyBy('id');

        if ($people->isEmpty()) {
            return;
        }

        $managers = User::query()->whereIn('id', $people->pluck('reports_to_id')->filter()->unique()->values())->where('is_active', true)->get()->keyBy('id');
        $seconds = User::query()->whereIn('id', $managers->pluck('reports_to_id')->filter()->unique()->values())->where('is_active', true)->get()->keyBy('id');
        $headIds = Department::query()->whereIn('id', $people->pluck('department_id')->filter()->unique()->values())->pluck('head_user_id', 'id');
        $heads = User::query()->whereIn('id', $headIds->filter()->unique()->values())->where('is_active', true)->get()->keyBy('id');

        foreach ($people as $person) {
            $manager = $person->reports_to_id === null ? null : $managers->get($person->reports_to_id);
            $second = $manager?->reports_to_id === null ? null : $seconds->get($manager->reports_to_id);
            $headId = $person->department_id === null ? null : $headIds->get($person->department_id);
            $hod = $headId === null ? null : $heads->get($headId);

            $this->chains[$person->id] = [
                'manager' => $manager?->id === $person->id ? null : $manager,
                'second' => $second?->id === $person->id ? null : $second,
                'hod' => $hod?->id === $person->id ? null : $hod,
            ];
        }
    }

    /**
     * The people above someone: manager, second-level manager and department head. A missing link, an inactive
     * account or the person themselves is left out.
     *
     * @return array{manager: User|null, second: User|null, hod: User|null}
     */
    public function chain(User $person): array
    {
        if (isset($this->chains[$person->id])) {
            return $this->chains[$person->id];
        }

        $manager = $person->reports_to_id === null ? null : User::query()->whereKey($person->reports_to_id)->where('is_active', true)->first();
        $second = $manager?->reports_to_id === null ? null : User::query()->whereKey($manager->reports_to_id)->where('is_active', true)->first();
        $headId = $person->department_id === null ? null : Department::query()->whereKey($person->department_id)->value('head_user_id');
        $hod = $headId === null ? null : User::query()->whereKey($headId)->where('is_active', true)->first();

        return $this->chains[$person->id] = [
            'manager' => $manager?->id === $person->id ? null : $manager,
            'second' => $second?->id === $person->id ? null : $second,
            'hod' => $hod?->id === $person->id ? null : $hod,
        ];
    }

    public function isManager(User $actor, User $person): bool
    {
        return $actor->id !== $person->id && $this->chain($person)['manager']?->id === $actor->id;
    }

    /** The person, their manager and second-level manager. */
    public function inManagerChain(User $actor, User $person): bool
    {
        $chain = $this->chain($person);

        return $actor->id !== $person->id && in_array($actor->id, [$chain['manager']?->id, $chain['second']?->id], true);
    }

    public function canSee(User $actor, HrAppraisal $appraisal): bool
    {
        $person = $appraisal->user;

        return $actor->id === $person->id
            || $this->managesPerson($actor, $person)
            || $this->inManagerChain($actor, $person)
            || $this->chain($person)['hod']?->id === $actor->id;
    }

    /**
     * Who rates for the manager: the manager, or the person's HR when they have no manager. Never the person.
     */
    public function canRateAsManager(User $actor, User $person): bool
    {
        if ($actor->id === $person->id) {
            return false;
        }

        return $this->isManager($actor, $person) || ($this->chain($person)['manager'] === null && $this->managesPerson($actor, $person));
    }

    /**
     * The calibration levels an appraisal passes through, in order. A level with nobody in it, or with the same person
     * as an earlier level, is skipped. HR is always the last level and is held by the HR people who look after the
     * person.
     *
     * @return array<string, User|null> Level key to the person who acts there (null for HR).
     */
    public function levels(User $person): array
    {
        $chain = $this->chain($person);
        $levels = [];
        $seen = [];

        foreach (['rm' => $chain['manager'], 'second' => $chain['second'], 'hod' => $chain['hod']] as $level => $holder) {
            if ($holder !== null && ! isset($seen[$holder->id])) {
                $levels[$level] = $holder;
                $seen[$holder->id] = true;
            }
        }

        $levels['hr'] = null;

        return $levels;
    }

    /**
     * May act at an appraisal's current calibration level. Nobody calibrates their own appraisal. Below HR only the
     * level's holder acts; HR stands in only when that level no longer has a holder (see substitutesAt). At HR's level
     * the HR holder must not have given the manager's rating nor taken an earlier calibration step, so the HR
     * confirmation that ratings above 4.0 need is always a second pair of eyes.
     */
    public function canCalibrate(User $actor, HrAppraisal $appraisal): bool
    {
        return $this->calibrationRefusal($actor, $appraisal) === null;
    }

    /**
     * Why the actor may not act at the appraisal's current calibration level, or null when they may.
     */
    public function calibrationRefusal(User $actor, HrAppraisal $appraisal): ?string
    {
        $level = $appraisal->calibration_level;

        if ($actor->id === $appraisal->user_id) {
            return 'Nobody calibrates their own rating.';
        }

        if ($level === null || ! array_key_exists($level, self::LEVELS)) {
            return 'This rating is not waiting for calibration.';
        }

        if ($level !== 'hr') {
            $holder = $this->levels($appraisal->user)[$level] ?? null;

            if ($holder !== null) {
                return $holder->id === $actor->id ? null : 'This rating is with the '.lcfirst(self::LEVELS[$level]).' now.';
            }

            if (! $this->managesPerson($actor, $appraisal->user)) {
                return 'This rating is with HR now.';
            }

            return $this->tookPart($actor, $appraisal) ? 'You already took part in this rating, so another HR person stands in for the '.lcfirst(self::LEVELS[$level]).'.' : null;
        }

        if (! $this->managesPerson($actor, $appraisal->user)) {
            return 'This rating is with HR now.';
        }

        if ($this->tookPart($actor, $appraisal)) {
            return 'You gave the manager\'s rating or an earlier calibration step on this appraisal. Another HR person must confirm it.';
        }

        return null;
    }

    /** HR acting at a level below HR because that level no longer has a holder. */
    public function substitutesAt(User $actor, HrAppraisal $appraisal): bool
    {
        $level = $appraisal->calibration_level;

        return $level !== null && $level !== 'hr' && array_key_exists($level, self::LEVELS)
            && ($this->levels($appraisal->user)[$level] ?? null) === null
            && $this->canCalibrate($actor, $appraisal);
    }

    /**
     * The people who may act at an appraisal's current calibration level.
     *
     * @return Collection<int, User>
     */
    public function calibrators(HrAppraisal $appraisal): Collection
    {
        $level = $appraisal->calibration_level;

        if ($level === null || ! array_key_exists($level, self::LEVELS)) {
            return collect();
        }

        $holder = $level === 'hr' ? null : ($this->levels($appraisal->user)[$level] ?? null);

        if ($holder !== null) {
            return collect([$holder]);
        }

        return $this->access->hrPeople(about: $appraisal->user)->filter(fn (User $member): bool => $this->canCalibrate($member, $appraisal))->values();
    }

    /** Gave the manager's rating or took a calibration step on the appraisal. */
    private function tookPart(User $actor, HrAppraisal $appraisal): bool
    {
        if ($appraisal->manager_rated_by === $actor->id) {
            return true;
        }

        return $appraisal->relationLoaded('calibrationSteps')
            ? $appraisal->calibrationSteps->contains('actor_id', $actor->id)
            : $appraisal->calibrationSteps()->where('actor_id', $actor->id)->exists();
    }

    /**
     * The people whose appraisals a manager looks after: direct reports and their direct reports.
     *
     * @return list<int>
     */
    public function teamIds(User $manager): array
    {
        $direct = User::query()->where('reports_to_id', $manager->id)->where('id', '!=', $manager->id)->pluck('id')->all();
        $indirect = $direct === [] ? [] : User::query()->whereIn('reports_to_id', $direct)->where('id', '!=', $manager->id)->pluck('id')->all();

        return array_values(array_unique([...$direct, ...$indirect]));
    }
}
