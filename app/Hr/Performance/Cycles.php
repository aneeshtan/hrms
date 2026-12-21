<?php

namespace App\Hr\Performance;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Models\HrAppraisal;
use App\Models\HrAppraisalCompetency;
use App\Models\HrAppraisalCycle;
use App\Models\HrCompany;
use App\Models\HrRating;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Team\Departments;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Appraisal cycles: HR sets one up for a year, then moves it phase by phase from goal setting to closed. Each phase
 * change tells, in the bell, the people who must act. Closing writes each person's final rating to hr_ratings; HR may close single appraisals without a rating first.
 *
 * A cycle covers the whole group (no company and no country, set up by group HR), one country, or one company with
 * its branches (set up by HR who look after all of it). Two cycles of the same year never cover the same person.
 */
final class Cycles
{
    /** The dates a cycle carries, in the order they come. */
    public const DATES = [
        'goal_setting_from' => 'Goal setting opens',
        'goal_setting_to' => 'Goal setting closes',
        'mid_year_from' => 'Mid-year check-in opens',
        'mid_year_to' => 'Mid-year check-in closes',
        'self_due_on' => 'Self appraisal due',
        'manager_due_on' => 'Manager appraisal due',
        'calibration_due_on' => 'Calibration due',
    ];

    /** How many people are enrolled or told per database round trip. */
    private const CHUNK = 500;

    /** @var Collection<int, HrCompany>|null */
    private ?Collection $companies = null;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $hrAccess,
        private readonly PerformanceAccess $access,
    ) {}

    /** The latest open cycle anywhere in the group. Use currentFor to find a person's own cycle. */
    public function current(): ?HrAppraisalCycle
    {
        return HrAppraisalCycle::query()
            ->whereNotIn('status', [HrAppraisalCycle::DRAFT, HrAppraisalCycle::CLOSED])
            ->orderByDesc('year')
            ->first();
    }

    /** The open cycle a person works in now: the latest open one that covers them. */
    public function currentFor(User $person): ?HrAppraisalCycle
    {
        return $this->open()->first(fn (HrAppraisalCycle $cycle): bool => $this->covers($cycle, $person));
    }

    /**
     * Every open cycle, newest year first.
     *
     * @return Collection<int, HrAppraisalCycle>
     */
    public function open(): Collection
    {
        return HrAppraisalCycle::query()
            ->whereNotIn('status', [HrAppraisalCycle::DRAFT, HrAppraisalCycle::CLOSED])
            ->orderByDesc('year')
            ->orderBy('id')
            ->get();
    }

    /**
     * The companies and branches a cycle covers, or null when it covers the whole group.
     *
     * @return list<int>|null
     */
    public function audience(HrAppraisalCycle $cycle): ?array
    {
        return $this->audienceOf($this->companyIdOf($cycle), $cycle->country);
    }

    /** Whether the cycle's audience takes in the person. Someone with no company is only in a whole-group cycle. */
    public function covers(HrAppraisalCycle $cycle, User $person): bool
    {
        $ids = $this->audience($cycle);

        return $ids === null || in_array($person->employeeProfile?->company_id, $ids, true);
    }

    /** Who the cycle is for, in words: "Whole group", a country code or a company's name. */
    public function audienceLabel(HrAppraisalCycle $cycle): string
    {
        $companyId = $this->companyIdOf($cycle);

        if ($companyId !== null) {
            return $this->companies()->get($companyId)?->name ?? 'A company';
        }

        return $cycle->country !== null ? 'Country '.$cycle->country : 'Whole group';
    }

    /**
     * Sets up, changes and moves the cycle: group HR for a whole-group cycle, otherwise HR who look after every
     * company and branch it covers.
     */
    public function managesCycle(User $actor, HrAppraisalCycle $cycle): bool
    {
        return $this->managesAudience($actor, $this->companyIdOf($cycle), $cycle->country);
    }

    /**
     * The cycles an HR person or a viewer works with: whole-group cycles and those covering anyone in their reach.
     *
     * @return Collection<int, HrAppraisalCycle>
     */
    public function visibleTo(User $actor): Collection
    {
        $scope = $this->hrAccess->visible($actor);

        if ($scope->isEmpty()) {
            return collect();
        }

        return HrAppraisalCycle::query()->withCount('appraisals')->orderByDesc('year')->orderBy('id')->get()
            ->filter(function (HrAppraisalCycle $cycle) use ($scope): bool {
                $ids = $this->audience($cycle);

                return $scope->isAll() || $ids === null || array_intersect($ids, $scope->companyIds) !== [];
            })
            ->values();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(array $input, User $actor): HrAppraisalCycle
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        $year = (int) $input['year'];
        $companyId = ($input['company_id'] ?? null) ? (int) $input['company_id'] : null;
        $country = $companyId === null && ($input['country'] ?? null) ? strtoupper(trim((string) $input['country'])) : null;

        if ($companyId !== null && ! $this->companies()->has($companyId)) {
            throw new LeaveDenied('Choose a company of the group.');
        }

        if (! $this->managesAudience($actor, $companyId, $country)) {
            throw new LeaveDenied($companyId === null && $country === null
                ? 'Only HR for the whole group sets up a cycle for everyone. Choose your country or company.'
                : 'You can set up a cycle only for companies you look after.');
        }

        $audience = $this->audienceOf($companyId, $country);
        $clash = HrAppraisalCycle::query()->where('year', $year)->get()
            ->first(fn (HrAppraisalCycle $other): bool => $this->overlaps($audience, $this->audience($other)));

        if ($clash !== null) {
            throw new LeaveDenied($clash->company_id === null && $clash->country === null && $companyId === null && $country === null
                ? 'There is already an appraisal cycle for '.$year.'.'
                : 'There is already an appraisal cycle for '.$year.' that covers some of these people: '.$clash->name.' ('.$this->audienceLabel($clash).').');
        }

        $cycle = HrAppraisalCycle::query()->create([
            'year' => $year,
            'company_id' => $companyId,
            'country' => $country,
            'name' => trim((string) (($input['name'] ?? '') ?: 'Performance appraisal '.$year)),
            'status' => HrAppraisalCycle::DRAFT,
            'cut_off_on' => ($input['cut_off_on'] ?? null) ?: $year.'-10-01',
            'goal_weight' => 70,
            'competency_weight' => 30,
            'competencies' => HrAppraisalCycle::DEFAULT_COMPETENCIES,
            'created_by' => $actor->id,
            ...$this->dates($input),
        ]);

        $this->audit->record('hr_appraisal_cycle_created', $actor, 'hr_appraisal_cycle', $cycle->id, null, ['year' => $cycle->year, 'name' => $cycle->name, 'company_id' => $companyId, 'country' => $country]);

        return $cycle;
    }

    /**
     * Changes a cycle's name, dates, cut-off, weights and competencies. Weights and competencies are fixed once the
     * appraisal phase starts, because ratings are given against them.
     *
     * @param  array<string, mixed>  $input
     */
    public function update(HrAppraisalCycle $cycle, array $input, User $actor): HrAppraisalCycle
    {
        $this->authorizeCycle($actor, $cycle);

        if ($cycle->status === HrAppraisalCycle::CLOSED) {
            throw new LeaveDenied('This cycle is closed and can no longer change.');
        }

        $before = $cycle->only(['name', 'cut_off_on', 'goal_weight', 'competency_weight', 'competencies', ...array_keys(self::DATES)]);
        $changes = ['name' => trim((string) $input['name']), 'cut_off_on' => $input['cut_off_on'], ...$this->dates($input)];
        $ratingsStarted = in_array($cycle->status, [HrAppraisalCycle::APPRAISAL, HrAppraisalCycle::CALIBRATION], true);
        $competencies = $this->competencyList((string) ($input['competencies'] ?? ''));
        $goalWeight = (int) $input['goal_weight'];
        $competencyWeight = (int) $input['competency_weight'];

        if ($goalWeight + $competencyWeight !== 100) {
            throw new LeaveDenied('The goals and competencies weights must add up to 100.');
        }

        if ($competencies === []) {
            throw new LeaveDenied('List at least one competency, one on each line.');
        }

        $weightsChanged = $goalWeight !== $cycle->goal_weight || $competencies !== $cycle->competencies;

        if ($ratingsStarted && $weightsChanged) {
            throw new LeaveDenied('Weights and competencies cannot change once the appraisal phase has started.');
        }

        $cycle->update([...$changes, 'goal_weight' => $goalWeight, 'competency_weight' => $competencyWeight, 'competencies' => $competencies]);

        if (! $ratingsStarted) {
            $cycle->appraisals()->chunkById(self::CHUNK, function (Collection $appraisals) use ($competencies): void {
                foreach ($appraisals as $appraisal) {
                    $this->syncCompetencies($appraisal, $competencies);
                }
            });
        }

        $this->audit->record('hr_appraisal_cycle_updated', $actor, 'hr_appraisal_cycle', $cycle->id, $this->plain($before), $this->plain($cycle->only(array_keys($before))));

        return $cycle;
    }

    /**
     * Moves a cycle to its next phase and tells the people who must act. Opening goal setting brings everyone eligible
     * into the cycle; closing writes the final ratings.
     *
     * @return int How many people were told.
     */
    public function advance(HrAppraisalCycle $cycle, User $actor): int
    {
        $this->authorizeCycle($actor, $cycle);

        $next = $cycle->nextPhase();

        if ($next === null) {
            throw new LeaveDenied('This cycle is already closed.');
        }

        $audience = $this->audience($cycle);

        if ($next === HrAppraisalCycle::GOAL_SETTING && $this->open()->contains(fn (HrAppraisalCycle $other): bool => $other->id !== $cycle->id && $this->overlaps($audience, $this->audience($other)))) {
            throw new LeaveDenied('Another appraisal cycle for some of these people is still open. Close it before opening this one.');
        }

        if ($next === HrAppraisalCycle::CLOSED) {
            $this->close($cycle, $actor);

            return 0;
        }

        $before = $cycle->status;
        $added = DB::transaction(function () use ($cycle, $next): int {
            $cycle->update(['status' => $next]);

            return $this->enrol($cycle);
        });

        $this->audit->record('hr_appraisal_phase_changed', $actor, 'hr_appraisal_cycle', $cycle->id, ['status' => $before], ['status' => $next], ['people_added' => $added]);

        return $this->tellPhase($cycle);
    }

    /**
     * The people who belong in a cycle: active staff of its companies (everyone, for a whole-group cycle) who joined
     * before its cut-off date (or whose joining date is not recorded), consultants left out, and nobody already
     * appraised in another cycle of the same year. Built in the database; walk it in chunks.
     *
     * @return Builder<User>
     */
    public function eligibleQuery(HrAppraisalCycle $cycle): Builder
    {
        $audience = $this->audience($cycle);
        $cutOff = $cycle->cut_off_on->toDateString();

        return Departments::staff(User::query())
            ->whereNotExists(fn ($consultants) => $consultants->selectRaw('1')->from('employee_profiles')
                ->whereColumn('employee_profiles.user_id', 'users.id')
                ->where('employee_profiles.employment_type', 'consultant'))
            ->whereNotExists(fn ($late) => $late->selectRaw('1')->from('employee_profiles')
                ->whereColumn('employee_profiles.user_id', 'users.id')
                ->whereNotNull('employee_profiles.joined_on')
                ->whereDate('employee_profiles.joined_on', '>=', $cutOff))
            ->when($audience !== null, fn ($people) => $people->whereIn('users.id', fn ($profiles) => $profiles
                ->select('user_id')->from('employee_profiles')->whereIn('company_id', $audience === [] ? [0] : $audience)))
            ->whereNotExists(fn ($elsewhere) => $elsewhere->selectRaw('1')->from('hr_appraisals')
                ->join('hr_appraisal_cycles', 'hr_appraisal_cycles.id', '=', 'hr_appraisals.cycle_id')
                ->whereColumn('hr_appraisals.user_id', 'users.id')
                ->where('hr_appraisal_cycles.year', $cycle->year)
                ->where('hr_appraisal_cycles.id', '!=', $cycle->id));
    }

    /**
     * The people who belong in a cycle, by name.
     *
     * @return Collection<int, User>
     */
    public function eligible(HrAppraisalCycle $cycle): Collection
    {
        return $this->eligibleQuery($cycle)->with('employeeProfile')->orderBy('name')->get();
    }

    /**
     * Gives every eligible person not yet in the cycle an appraisal, a chunk at a time.
     *
     * @return int How many were added.
     */
    public function enrol(HrAppraisalCycle $cycle): int
    {
        $added = 0;

        $this->eligibleQuery($cycle)
            ->whereNotIn('users.id', fn ($inCycle) => $inCycle->select('user_id')->from('hr_appraisals')->where('cycle_id', $cycle->id))
            ->select('users.id')
            ->chunkById(self::CHUNK, function (Collection $people) use ($cycle, &$added): void {
                foreach ($people as $person) {
                    $appraisal = $cycle->appraisals()->create(['user_id' => $person->id, 'goals_status' => HrAppraisal::GOALS_DRAFT]);
                    $this->syncCompetencies($appraisal, $cycle->competencies);
                    $added++;
                }
            }, 'users.id', 'id');

        return $added;
    }

    /**
     * HR closes one appraisal without a rating, with a reason: someone who left, was on long leave or joined too late
     * to be rated. It drops out of calibration and gets no final rating when the cycle closes. The step is kept in the
     * appraisal's calibration history.
     */
    public function closeWithoutRating(HrAppraisal $appraisal, string $reason, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->hrAccess->authorizePerson($actor, $appraisal->user);

        $reason = trim($reason);

        if ($actor->id === $appraisal->user_id) {
            throw new LeaveDenied('You cannot close your own appraisal.');
        }

        if (in_array($appraisal->cycle->status, [HrAppraisalCycle::DRAFT, HrAppraisalCycle::CLOSED], true)) {
            throw new LeaveDenied('Appraisals are closed without a rating only while their cycle is open.');
        }

        if ($appraisal->calibration_level === PerformanceAccess::CLOSED_WITHOUT_RATING) {
            throw new LeaveDenied('This appraisal is already closed without a rating.');
        }

        if ($appraisal->calibration_level === 'done') {
            throw new LeaveDenied('This rating is fully calibrated. It becomes the final rating when the cycle closes.');
        }

        if ($reason === '') {
            throw new LeaveDenied('Give a reason for closing this appraisal without a rating.');
        }

        $before = ['calibration_level' => $appraisal->calibration_level, 'calibrated_rating' => $appraisal->calibrated_rating];

        DB::transaction(function () use ($appraisal, $actor, $reason): void {
            $appraisal->calibrationSteps()->create([
                'level' => PerformanceAccess::CLOSED_WITHOUT_RATING,
                'actor_id' => $actor->id,
                'rating_before' => $appraisal->calibrated_rating,
                'rating_after' => null,
                'reason' => mb_substr($reason, 0, 1000),
            ]);

            $appraisal->update(['calibration_level' => PerformanceAccess::CLOSED_WITHOUT_RATING, 'calibrated_rating' => null]);
        });

        $this->audit->record('hr_appraisal_closed_without_rating', $actor, 'hr_appraisal', $appraisal->id, $before, ['calibration_level' => PerformanceAccess::CLOSED_WITHOUT_RATING]);
    }

    /**
     * Closes a cycle and writes each person's final rating. Refused while any appraisal is not fully calibrated (HR
     * may close those without a rating instead) and while any rating above 4.0 still waits for HR's confirmation.
     */
    private function close(HrAppraisalCycle $cycle, User $actor): void
    {
        $open = $cycle->appraisals()
            ->with('user:id,name')
            ->where(fn ($query) => $query->whereNull('calibration_level')->orWhereNotIn('calibration_level', ['done', PerformanceAccess::CLOSED_WITHOUT_RATING]))
            ->get()
            ->sortBy('user.name');

        if ($open->isNotEmpty()) {
            $names = $open->take(10)->pluck('user.name')->implode(', ').($open->count() > 10 ? ' and '.($open->count() - 10).' more' : '');

            throw new LeaveDenied($open->count().' '.($open->count() === 1 ? 'appraisal is' : 'appraisals are').' not fully calibrated: '.$names.'. Finish their calibration or close them without a rating before closing the cycle.');
        }

        $waiting = $cycle->appraisals()
            ->with('user:id,name')
            ->where('calibration_level', 'done')
            ->where('calibrated_rating', '>', Scoring::HR_CONFIRM_ABOVE)
            ->whereNull('hr_confirmed_at')
            ->get();

        if ($waiting->isNotEmpty()) {
            throw new LeaveDenied('Ratings above '.number_format(Scoring::HR_CONFIRM_ABOVE, 1).' need HR\'s calibration confirmation before the cycle closes. Still waiting: '.$waiting->pluck('user.name')->implode(', ').'.');
        }

        $written = DB::transaction(function () use ($cycle): int {
            $written = 0;

            foreach ($cycle->appraisals()->where('calibration_level', 'done')->whereNotNull('calibrated_rating')->get() as $appraisal) {
                $appraisal->update(['final_rating' => $appraisal->calibrated_rating, 'calibration_level' => null]);
                HrRating::query()->updateOrCreate(
                    ['user_id' => $appraisal->user_id, 'year' => $cycle->year],
                    ['rating' => $appraisal->calibrated_rating, 'source' => HrRating::APPRAISAL, 'appraisal_id' => $appraisal->id],
                );
                $written++;
            }

            $cycle->update(['status' => HrAppraisalCycle::CLOSED, 'closed_at' => now()]);

            return $written;
        });

        $without = $cycle->appraisals()->where('calibration_level', PerformanceAccess::CLOSED_WITHOUT_RATING)->count();

        $this->audit->record('hr_appraisal_phase_changed', $actor, 'hr_appraisal_cycle', $cycle->id, ['status' => HrAppraisalCycle::CALIBRATION], ['status' => HrAppraisalCycle::CLOSED], ['ratings_written' => $written, 'closed_without_rating' => $without]);
    }

    /**
     * Tells the people who must act in the cycle's new phase.
     *
     * @return int How many people were told.
     */
    private function tellPhase(HrAppraisalCycle $cycle): int
    {
        /** @var array<int, array{user: User, title: string, body: string, url: string}> $notices */
        $notices = [];
        $index = route('hr.performance.index');

        $add = function (?User $user, string $title, string $body, string $url) use (&$notices): void {
            if ($user !== null && $user->is_active && ! isset($notices[$user->id])) {
                $notices[$user->id] = ['user' => $user, 'title' => $title, 'body' => $body, 'url' => $url];
            }
        };

        $cycle->appraisals()->with('user')->chunkById(self::CHUNK, function (Collection $appraisals) use ($cycle, $add, $index): void {
            $this->access->preloadChains($appraisals->pluck('user'));

            foreach ($appraisals as $appraisal) {
                $url = route('hr.performance.show', $appraisal);
                $manager = $this->access->chain($appraisal->user)['manager'];

                match ($cycle->status) {
                    HrAppraisalCycle::GOAL_SETTING => $add($appraisal->user, 'Set your goals for '.$cycle->name, 'Draft your goals, with weights adding up to 100, and send them to your manager'.$this->by($cycle->goal_setting_to).'.', $url),
                    HrAppraisalCycle::MID_YEAR => [
                        $add($appraisal->user, 'Mid-year check-in is open', 'Write a short progress note on each of your goals'.$this->by($cycle->mid_year_to).'.', $url),
                        $add($manager, 'Mid-year check-in is open', 'Write a short progress note on your team\'s goals'.$this->by($cycle->mid_year_to).'.', $index.'#team'),
                    ],
                    HrAppraisalCycle::APPRAISAL => [
                        $add($appraisal->user, 'Rate yourself for '.$cycle->name, 'Rate each goal and competency from 1 to 5'.$this->by($cycle->self_due_on).'. Your manager rates after you.', $url),
                        $add($manager, 'Appraisals are open', 'Rate your team after each person rates themselves'.$this->by($cycle->manager_due_on).'.', $index.'#team'),
                    ],
                    HrAppraisalCycle::CALIBRATION => $add($manager, 'Calibration is open', 'Confirm or change your team\'s overall ratings and set each person\'s potential'.$this->by($cycle->calibration_due_on).'.', $index.'#calibrate'),
                    default => null,
                };
            }
        });

        if ($cycle->status === HrAppraisalCycle::CALIBRATION) {
            foreach ($this->hrPeopleOf($cycle) as $member) {
                $add($member, 'Calibration is open', 'Ratings reach HR after the managers. Ratings above 4.0 need your confirmation before the cycle closes.', $index.'#calibrate');
            }
        }

        foreach ($notices as $notice) {
            $notice['user']->notify(new HrNotice(HrNotice::APPRAISAL_PHASE, $notice['title'], $notice['body'], $notice['url']));
        }

        return count($notices);
    }

    /**
     * The HR people who look after someone in the cycle: those covering the companies its people work in, and group
     * HR when anyone in it has no company.
     *
     * @return Collection<int, User>
     */
    private function hrPeopleOf(HrAppraisalCycle $cycle): Collection
    {
        $companyIds = DB::table('hr_appraisals')
            ->leftJoin('employee_profiles', 'employee_profiles.user_id', '=', 'hr_appraisals.user_id')
            ->where('hr_appraisals.cycle_id', $cycle->id)
            ->distinct()
            ->pluck('employee_profiles.company_id');

        return $companyIds
            ->flatMap(fn (mixed $companyId) => $this->hrAccess->hrPeopleForCompany($companyId === null ? null : (int) $companyId))
            ->unique('id')
            ->values();
    }

    /** @throws AuthorizationException */
    private function authorizeCycle(User $actor, HrAppraisalCycle $cycle): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        if (! $this->managesCycle($actor, $cycle)) {
            throw new AuthorizationException($cycle->company_id === null && $cycle->country === null
                ? 'Only HR for the whole group can change a cycle for everyone.'
                : 'This cycle covers people you do not look after.');
        }
    }

    private function managesAudience(User $actor, ?int $companyId, ?string $country): bool
    {
        if ($companyId !== null) {
            return $this->hrAccess->managesCompany($actor, $companyId);
        }

        if ($country === null) {
            return $this->hrAccess->managesGroup($actor);
        }

        $inCountry = $this->companies()->where('country', $country);

        return $this->hrAccess->managesGroup($actor)
            || ($inCountry->isNotEmpty() && $inCountry->every(fn (HrCompany $company): bool => $this->hrAccess->managesCompany($actor, $company->id)));
    }

    /**
     * @return list<int>|null
     */
    private function audienceOf(?int $companyId, ?string $country): ?array
    {
        if ($companyId !== null) {
            $ids = [];
            $queue = [$companyId];

            while ($queue !== []) {
                $id = array_shift($queue);

                if (in_array($id, $ids, true) || ! $this->companies()->has($id)) {
                    continue;
                }

                $ids[] = $id;
                array_push($queue, ...$this->companies()->where('parent_id', $id)->keys()->all());
            }

            return $ids;
        }

        return $country === null ? null : $this->companies()->where('country', $country)->keys()->map(fn (mixed $id): int => (int) $id)->values()->all();
    }

    /**
     * @param  list<int>|null  $one
     * @param  list<int>|null  $other
     */
    private function overlaps(?array $one, ?array $other): bool
    {
        return $one === null || $other === null || array_intersect($one, $other) !== [];
    }

    private function companyIdOf(HrAppraisalCycle $cycle): ?int
    {
        return $cycle->company_id === null ? null : (int) $cycle->company_id;
    }

    /** @return Collection<int, HrCompany> */
    private function companies(): Collection
    {
        return $this->companies ??= HrCompany::query()->get(['id', 'name', 'kind', 'parent_id', 'country'])->keyBy('id');
    }

    private function by(?\DateTimeInterface $date): string
    {
        return $date === null ? '' : ' by '.$date->format('j M Y');
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string|null>
     */
    private function dates(array $input): array
    {
        $dates = [];

        foreach (array_keys(self::DATES) as $column) {
            $dates[$column] = ($input[$column] ?? null) ?: null;
        }

        return $dates;
    }

    /**
     * One competency per line, trimmed, without repeats.
     *
     * @return list<string>
     */
    private function competencyList(string $text): array
    {
        $names = array_map(fn (string $line): string => mb_substr(trim($line), 0, 80), preg_split('/\R/', $text) ?: []);

        return array_values(array_unique(array_filter($names, fn (string $name): bool => $name !== '')));
    }

    /**
     * @param  list<string>  $names
     */
    private function syncCompetencies(HrAppraisal $appraisal, array $names): void
    {
        HrAppraisalCompetency::query()->where('appraisal_id', $appraisal->id)->whereNotIn('name', $names)->whereNull('self_rating')->whereNull('manager_rating')->delete();
        $existing = HrAppraisalCompetency::query()->where('appraisal_id', $appraisal->id)->pluck('name')->all();

        foreach (array_diff($names, $existing) as $name) {
            $appraisal->competencies()->create(['name' => $name]);
        }
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function plain(array $values): array
    {
        return array_map(fn (mixed $value): mixed => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value, $values);
    }
}
