<?php

namespace App\Hr\Shifts;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Org\Organisation;
use App\Models\HrRosterDay;
use App\Models\HrRosterPattern;
use App\Models\HrShift;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Team\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who works which shift. HR set the roster of the people they look after, and a manager that of their direct
 * reports; nobody sets their own. A person has a repeating weekly pattern from a date and one-off days over it. Every
 * change is a draft until it is published: publishing makes it count for attendance and tells each person whose
 * roster changed. A day can only take a shift of the person's company or of the company above their branch.
 */
final class Rosters
{
    /** People a page on the roster. */
    public const PER_PAGE = 50;

    public function __construct(
        private readonly HrAccess $access,
        private readonly Organisation $organisation,
        private readonly AuditLogger $audit,
    ) {}

    /** Whether the actor sets this person's roster: their HR or their manager, never their own. */
    public function canSet(User $actor, User $person): bool
    {
        return $actor->id !== $person->id && ($person->reports_to_id === $actor->id || $this->access->managesPerson($actor, $person));
    }

    /** Whether the actor sets anyone's roster at all. */
    public function setsAny(User $actor): bool
    {
        return $this->access->manages($actor) || User::query()->where('reports_to_id', $actor->id)->where('is_active', true)->exists();
    }

    /**
     * Narrows a query of users to those whose roster the actor sets.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scope(User $actor, Builder $query): Builder
    {
        $scope = $this->access->managed($actor);
        $query = Departments::staff($query)->whereKeyNot($actor->id);

        if ($scope->isAll()) {
            return $query;
        }

        if ($scope->isEmpty()) {
            return $query->where('reports_to_id', $actor->id);
        }

        return $query->where(fn ($people) => $people
            ->where(fn ($inScope) => $scope->constrainUsers($inScope))
            ->orWhere('reports_to_id', $actor->id));
    }

    /**
     * The shifts a person can be given: those of their company and of the company above their branch.
     *
     * @return Collection<int, HrShift>
     */
    public function shiftsFor(User $person): Collection
    {
        $company = $this->organisation->companyOf($person);

        if ($company === null) {
            return collect();
        }

        return HrShift::query()->whereIn('company_id', array_filter([$company->id, $company->parent_id]))->where('is_active', true)
            ->orderBy('starts_at')->orderBy('name')->get();
    }

    /**
     * The roster rows of people over a run of days, by "user id|Y-m-d".
     *
     * @param  list<int>  $userIds
     * @return Collection<string, HrRosterDay>
     */
    public function days(array $userIds, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return HrRosterDay::query()->whereIn('user_id', $userIds)
            ->whereDate('work_date', '>=', $from->toDateString())->whereDate('work_date', '<=', $to->toDateString())
            ->get()->keyBy(fn (HrRosterDay $day): string => $day->user_id.'|'.$day->work_date->toDateString());
    }

    /**
     * Sets days of people's rosters as drafts. Each value is a shift id, "off", or "" to follow the weekly pattern.
     *
     * @param  array<int|string, array<string, string|null>>  $cells  By user id, then by Y-m-d.
     * @return int How many days changed.
     */
    public function setDays(User $actor, array $cells): int
    {
        $people = User::query()->whereIn('id', array_map('intval', array_keys($cells)))->with('employeeProfile')->get()->keyBy('id');
        $changed = 0;

        DB::transaction(function () use ($actor, $cells, $people, &$changed): void {
            foreach ($cells as $userId => $days) {
                $person = $people->get((int) $userId);

                if ($person === null || ! $this->canSet($actor, $person)) {
                    throw new LeaveDenied('You set the roster only of your direct reports and the people you do HR for.');
                }

                $allowed = $this->shiftsFor($person)->pluck('id')->map(fn (int $id): string => (string) $id)->all();

                foreach ((array) $days as $date => $value) {
                    $value = trim((string) $value);

                    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date) !== 1) {
                        continue;
                    }

                    if ($value !== '' && $value !== HrRosterDay::OFF && ! in_array($value, $allowed, true)) {
                        throw new LeaveDenied('That shift is not one of '.$person->name.'\'s company.');
                    }

                    $changed += $this->setDay($person, (string) $date, $value, $actor) ? 1 : 0;
                }
            }
        });

        if ($changed > 0) {
            $this->audit->record('hr_roster_days_set', $actor, 'user', $actor->id, null, ['people' => count($cells), 'days' => $changed]);
        }

        return $changed;
    }

    /**
     * Sets a person's weekly pattern from a date, as a draft. A draft pattern from the same date is replaced.
     *
     * @param  array<int|string, string|null>  $week  ISO weekday (1 = Monday) => shift id, "off" or "".
     */
    public function setPattern(User $actor, User $person, CarbonImmutable $startsOn, array $week): HrRosterPattern
    {
        if (! $this->canSet($actor, $person)) {
            throw new LeaveDenied('You set the roster only of your direct reports and the people you do HR for.');
        }

        $person->loadMissing('employeeProfile');
        $allowed = $this->shiftsFor($person)->pluck('id')->map(fn (int $id): string => (string) $id)->all();
        $clean = [];

        foreach (range(1, 7) as $weekday) {
            $value = trim((string) ($week[$weekday] ?? $week[(string) $weekday] ?? ''));

            if ($value !== '' && $value !== HrRosterDay::OFF && ! in_array($value, $allowed, true)) {
                throw new LeaveDenied('That shift is not one of '.$person->name.'\'s company.');
            }

            $clean[(string) $weekday] = $value === '' ? null : $value;
        }

        $pattern = HrRosterPattern::query()->where('user_id', $person->id)->whereDate('starts_on', $startsOn->toDateString())->whereNull('published_at')->first()
            ?? new HrRosterPattern(['user_id' => $person->id, 'starts_on' => $startsOn->toDateString()]);
        $pattern->fill(['week' => $clean, 'created_by' => $actor->id])->save();
        $this->audit->record('hr_roster_pattern_set', $actor, 'user', $person->id, null, ['starts_on' => $startsOn->toDateString(), 'week' => $clean]);

        return $pattern;
    }

    /**
     * Copies the days set by hand in the week before into this week, as drafts, for the given people.
     *
     * @param  Collection<int, User>  $people
     */
    public function copyWeek(User $actor, Collection $people, CarbonImmutable $weekStart): int
    {
        $people = $people->filter(fn (User $person): bool => $this->canSet($actor, $person))->values();
        $last = $this->days($people->pluck('id')->all(), $weekStart->subWeek(), $weekStart->subDay());
        $cells = [];

        foreach ($last as $day) {
            $value = $day->showing();

            if ($value !== null) {
                $cells[$day->user_id][$day->work_date->addWeek()->toDateString()] = $value;
            }
        }

        $copied = 0;

        DB::transaction(function () use ($cells, $people, $actor, &$copied): void {
            foreach ($cells as $userId => $days) {
                $person = $people->firstWhere('id', $userId);

                foreach ($days as $date => $value) {
                    $copied += $this->setDay($person, $date, $value, $actor) ? 1 : 0;
                }
            }
        });

        $this->audit->record('hr_roster_week_copied', $actor, 'user', $actor->id, null, ['week' => $weekStart->toDateString(), 'days' => $copied]);

        return $copied;
    }

    /**
     * How many draft days and patterns wait to be published among the people the query gives.
     *
     * @param  Builder<User>  $people  Already narrowed to the actor's scope.
     */
    public function waiting(Builder $people): int
    {
        $ids = (clone $people)->select('users.id');

        return HrRosterDay::query()->whereIn('user_id', $ids)->whereNotNull('draft')->count()
            + HrRosterPattern::query()->whereIn('user_id', (clone $people)->select('users.id'))->whereNull('published_at')->count();
    }

    /**
     * Publishes every draft day and pattern of the people the query gives, and tells each person whose roster changed.
     *
     * @param  Builder<User>  $people  Already narrowed to the actor's scope.
     * @return int How many people were told.
     */
    public function publish(User $actor, Builder $people): int
    {
        $ids = (clone $people)->pluck('users.id')->all();
        $now = now();
        $told = [];

        DB::transaction(function () use ($ids, $now, &$told): void {
            foreach (array_chunk($ids, 500) as $batch) {
                foreach (HrRosterDay::query()->whereIn('user_id', $batch)->whereNotNull('draft')->lockForUpdate()->get() as $day) {
                    $published = $day->draft === HrRosterDay::CLEAR ? null : $day->draft;

                    if ($published === null) {
                        $day->delete();
                    } else {
                        $day->update(['published' => $published, 'draft' => null, 'published_at' => $now]);
                    }

                    $told[$day->user_id] = true;
                }

                foreach (HrRosterPattern::query()->whereIn('user_id', $batch)->whereNull('published_at')->get() as $pattern) {
                    HrRosterPattern::query()->where('user_id', $pattern->user_id)->whereDate('starts_on', $pattern->starts_on->toDateString())
                        ->whereNotNull('published_at')->delete();
                    $pattern->update(['published_at' => $now]);
                    $told[$pattern->user_id] = true;
                }
            }
        });

        foreach (User::query()->whereIn('id', array_keys($told))->get() as $person) {
            $person->notify(new HrNotice(
                HrNotice::ROSTER_PUBLISHED,
                'Your shifts are published',
                'See your shifts for the coming two weeks on the Attendance page.',
                route('hr.attendance.index').'#my-shifts',
            ));
        }

        $this->audit->record('hr_roster_published', $actor, 'user', $actor->id, null, ['people' => count($told)]);

        return count($told);
    }

    /** Sets one day as a draft. Returns whether anything changed. */
    private function setDay(User $person, string $date, string $value, User $actor): bool
    {
        $day = HrRosterDay::query()->where('user_id', $person->id)->whereDate('work_date', $date)->first();

        if ($day === null) {
            if ($value === '') {
                return false;
            }

            HrRosterDay::query()->create(['user_id' => $person->id, 'work_date' => $date, 'draft' => $value, 'updated_by' => $actor->id]);

            return true;
        }

        if (($day->showing() ?? '') === $value) {
            return false;
        }

        if ($value === '') {
            $draft = $day->published === null ? null : HrRosterDay::CLEAR;
        } else {
            $draft = $value === $day->published ? null : $value;
        }

        if ($draft === null && $day->published === null) {
            $day->delete();

            return true;
        }

        $day->update(['draft' => $draft, 'updated_by' => $actor->id]);

        return true;
    }
}
