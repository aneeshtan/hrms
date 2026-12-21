<?php

namespace App\Hr\Probation;

use App\Audit\AuditLogger;
use App\Hr\EmployeeFiles;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Models\EmployeeProfile;
use App\Models\HrProbationReview;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Probation decisions. As a probation nears its end (the daily HR warnings, App\Hr\HrAlerts) a review opens and the
 * person's manager is asked to recommend: confirm, extend to a new date with a reason, or do not confirm with a reason.
 * When the person has no active manager, HR who looks after them recommends. HR who looks after the person then
 * approves the recommendation, or sends it back; never the one who recommended, and never the person.
 *
 * On confirm the file records the outcome and the day, and the person and their manager are told. On extend the new
 * end date replaces the old one, no later than the longest probation of the person's company (ProbationRules) counted
 * from the joining date, and the cycle starts again as the new date nears. On do not confirm nothing is written: HR is
 * handed to the existing termination on Resignation and exit ("Probation not passed"), which has its own evidence and
 * second person; the person is never told by the system.
 */
final class Probations
{
    /** How far ahead the HR list looks. */
    public const LIST_DAYS = 30;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly EmployeeFiles $files,
        private readonly ProbationRules $rules,
    ) {}

    /**
     * Opens a review for a probation still to be decided, unless one is open already. Tells nobody: the caller does.
     */
    public function openFor(EmployeeProfile $profile): ?HrProbationReview
    {
        if (! $profile->probationOpen()) {
            return null;
        }

        return DB::transaction(function () use ($profile): HrProbationReview {
            $open = HrProbationReview::query()->where('user_id', $profile->user_id)->where('status', '!=', HrProbationReview::DECIDED)->lockForUpdate()->first();

            return $open ?? HrProbationReview::query()->create([
                'user_id' => $profile->user_id,
                'ends_on' => $profile->probation_ends_on->toDateString(),
                'status' => HrProbationReview::WAITING_MANAGER,
            ]);
        });
    }

    /** HR opens the review early, from the list, and the manager (or HR, with no manager) is asked. */
    public function start(User $person, User $actor): HrProbationReview
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->access->authorizePerson($actor, $person);
        $profile = EmployeeProfile::query()->where('user_id', $person->id)->first();

        if ($profile === null || ! $profile->probationOpen()) {
            throw new LeaveDenied($person->name.' has no probation waiting for a decision.');
        }

        $review = $this->openFor($profile);

        if ($review->wasRecentlyCreated) {
            $this->audit->record('hr_probation_review_opened', $actor, 'hr_probation_review', $review->id, null, ['user_id' => $person->id, 'ends_on' => $review->ends_on->toDateString()]);
            $this->askRecommender($review, $person);
        }

        return $review;
    }

    /**
     * Who is asked to recommend: the person's active manager, or the HR people who look after them when they have none.
     *
     * @return Collection<int, User>
     */
    public function recommenders(User $person): Collection
    {
        $manager = $person->reports_to_id === null ? null : User::query()->find($person->reports_to_id);

        if ($manager !== null && $manager->is_active && $manager->id !== $person->id) {
            return collect([$manager]);
        }

        return $this->access->hrPeople(about: $person)->where('id', '!=', $person->id)->values();
    }

    /** Tells the people asked to recommend that the review waits for them. */
    public function askRecommender(HrProbationReview $review, User $person): void
    {
        foreach ($this->recommenders($person) as $recommender) {
            $recommender->notify(new HrNotice(
                HrNotice::PROBATION_REVIEW,
                $person->name.': probation ends on '.$review->ends_on->format('j M Y'),
                'Recommend confirming, extending or not confirming. HR then approves it.',
                route('hr.movements.probation.show', $review),
            ));
        }
    }

    /** May open the review page: the person's manager, and HR who looks after the person. Never the person. */
    public function canSee(User $actor, HrProbationReview $review): bool
    {
        $person = $review->user;

        return $person !== null && $actor->id !== $person->id
            && ($person->reports_to_id === $actor->id || $this->access->managesPerson($actor, $person));
    }

    /** Recommends while the review waits for it: the manager, or HR who looks after the person. */
    public function canRecommend(User $actor, HrProbationReview $review): bool
    {
        return $review->status === HrProbationReview::WAITING_MANAGER && $this->canSee($actor, $review);
    }

    /** Approves a recommendation: HR who looks after the person, not the one who recommended. */
    public function canApprove(User $actor, HrProbationReview $review): bool
    {
        return $review->status === HrProbationReview::WAITING_HR
            && $review->user !== null
            && $actor->id !== $review->user_id
            && $actor->id !== $review->recommended_by
            && $this->access->managesPerson($actor, $review->user);
    }

    /** The latest end date an extension may set: the joining date plus the longest probation of their company. */
    public function latestEnd(User $person): ?CarbonImmutable
    {
        $profile = EmployeeProfile::query()->where('user_id', $person->id)->first();

        if ($profile?->joined_on === null) {
            return null;
        }

        return $profile->joined_on->addMonthsNoOverflow($this->rules->maxMonths($profile->company_id === null ? null : (int) $profile->company_id));
    }

    /**
     * The manager's (or HR's) recommendation.
     *
     * @param  array{recommendation: string, extend_to?: string|null, reason?: string|null}  $input
     */
    public function recommend(HrProbationReview $review, array $input, User $actor): HrProbationReview
    {
        if (! $this->canRecommend($actor, $review)) {
            throw new LeaveDenied($review->status === HrProbationReview::WAITING_MANAGER
                ? 'Only '.($review->user?->name ?? 'the person').'\'s manager, or their HR, recommends on this probation.'
                : 'This probation is already '.lcfirst(HrProbationReview::STATUSES[$review->status] ?? $review->status).'.');
        }

        $person = $review->user;
        $recommendation = $input['recommendation'];
        $reason = trim((string) ($input['reason'] ?? ''));
        $extendTo = null;

        if ($recommendation !== HrProbationReview::CONFIRM && $reason === '') {
            throw new LeaveDenied('Give the reason for '.($recommendation === HrProbationReview::EXTEND ? 'extending' : 'not confirming').' the probation.');
        }

        if ($recommendation === HrProbationReview::EXTEND) {
            $extendTo = CarbonImmutable::parse((string) ($input['extend_to'] ?? ''))->startOfDay();
            $current = EmployeeProfile::query()->where('user_id', $person->id)->value('probation_ends_on');
            $currentEnd = $current === null ? $review->ends_on : CarbonImmutable::parse($current);
            $latest = $this->latestEnd($person);

            if ($extendTo->lessThanOrEqualTo($currentEnd)) {
                throw new LeaveDenied('Extend the probation to a day after '.$currentEnd->format('j M Y').'.');
            }

            if ($latest !== null && $extendTo->greaterThan($latest)) {
                throw new LeaveDenied('A probation in '.($person->employeeProfile?->company?->name ?? 'this company').' runs at most until '.$latest->format('j M Y').', counted from the joining date.');
            }
        }

        $review->update([
            'status' => HrProbationReview::WAITING_HR,
            'recommendation' => $recommendation,
            'extend_to' => $extendTo?->toDateString(),
            'reason' => $reason === '' ? null : mb_substr($reason, 0, 500),
            'recommended_by' => $actor->id,
            'recommended_at' => now(),
            'decision_note' => null,
        ]);

        $this->audit->record('hr_probation_recommended', $actor, 'hr_probation_review', $review->id, null, $this->facts($review));

        foreach ($this->access->hrPeople(about: $person)->reject(fn (User $user): bool => in_array($user->id, [$actor->id, $person->id], true)) as $approver) {
            $approver->notify(new HrNotice(
                HrNotice::PROBATION_RECOMMENDED,
                $person->name.': '.lcfirst(HrProbationReview::RECOMMENDATIONS[$recommendation]).' the probation?',
                'Recommended by '.$actor->name.'. Someone other than them approves it.',
                route('hr.movements.probation.show', $review),
            ));
        }

        return $review;
    }

    /**
     * Approves the recommendation and carries it out. Gives back what HR does next, if anything: for "do not confirm",
     * the termination to prepare.
     */
    public function approve(HrProbationReview $review, ?string $note, User $actor): HrProbationReview
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        if (! $this->canApprove($actor, $review)) {
            throw new LeaveDenied(match (true) {
                $review->status !== HrProbationReview::WAITING_HR => 'There is no recommendation waiting for approval.',
                $actor->id === $review->recommended_by => 'You recommended this, so someone else in HR approves it.',
                default => 'HR who looks after '.($review->user?->name ?? 'the person').' approves this.',
            });
        }

        $person = $review->user;

        DB::transaction(function () use ($review, $note, $actor, $person): void {
            $review->update([
                'status' => HrProbationReview::DECIDED,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_note' => $note === null || $note === '' ? null : mb_substr($note, 0, 300),
            ]);

            match ($review->recommendation) {
                HrProbationReview::CONFIRM => $this->files->save($person, [
                    'probation_outcome' => 'confirmed',
                    'probation_confirmed_on' => LeaveDesk::today()->toDateString(),
                ], ['probation_outcome', 'probation_confirmed_on'], $actor),
                HrProbationReview::EXTEND => $this->files->save($person, [
                    'probation_ends_on' => $review->extend_to->toDateString(),
                    'probation_outcome' => 'extended',
                ], ['probation_ends_on', 'probation_outcome'], $actor),
                default => null,
            };

            $this->audit->record('hr_probation_approved', $actor, 'hr_probation_review', $review->id, null, $this->facts($review));
        });

        $this->tellDecided($review, $person, $actor);

        return $review;
    }

    /** Sends the recommendation back to be made again, saying why. */
    public function sendBack(HrProbationReview $review, string $note, User $actor): HrProbationReview
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        if ($review->status !== HrProbationReview::WAITING_HR || $review->user === null || ! $this->access->managesPerson($actor, $review->user) || $actor->id === $review->user_id) {
            throw new LeaveDenied('There is no recommendation here for you to send back.');
        }

        $recommender = $review->recommender;
        $review->update([
            'status' => HrProbationReview::WAITING_MANAGER,
            'recommendation' => null,
            'extend_to' => null,
            'reason' => null,
            'recommended_by' => null,
            'recommended_at' => null,
            'decision_note' => mb_substr($note, 0, 300),
        ]);

        $this->audit->record('hr_probation_sent_back', $actor, 'hr_probation_review', $review->id, null, ['user_id' => $review->user_id, 'note' => $note]);

        $recommender?->notify(new HrNotice(
            HrNotice::PROBATION_REVIEW,
            $review->user->name.': probation recommendation sent back',
            $actor->name.' sent it back: '.$note,
            route('hr.movements.probation.show', $review),
        ));

        return $review;
    }

    /**
     * The probations HR looks after that end within the next days or have passed with no decision, soonest first,
     * each with its open review.
     *
     * @return Collection<int, array{profile: EmployeeProfile, review: HrProbationReview|null, days: int}>
     */
    public function due(User $actor): Collection
    {
        $today = LeaveDesk::today();
        $profiles = $this->access->managed($actor)->constrainByUser(EmployeeProfile::query())
            ->whereNotNull('probation_ends_on')
            ->where(fn (Builder $query) => $query->whereNull('probation_outcome')->orWhere('probation_outcome', 'extended'))
            ->whereNull('left_on')
            ->whereDate('probation_ends_on', '<=', $today->addDays(self::LIST_DAYS)->toDateString())
            ->whereHas('user', fn (Builder $user) => $user->where('is_active', true))
            ->with(['user:id,name,reports_to_id', 'user.reportsTo:id,name', 'company:id,name'])
            ->orderBy('probation_ends_on')
            ->limit(500)
            ->get();
        $reviews = HrProbationReview::query()
            ->whereIn('user_id', $profiles->pluck('user_id'))
            ->where('status', '!=', HrProbationReview::DECIDED)
            ->get()
            ->keyBy('user_id');

        return $profiles->map(fn (EmployeeProfile $profile): array => [
            'profile' => $profile,
            'review' => $reviews->get($profile->user_id),
            'days' => (int) $today->diffInDays($profile->probation_ends_on, false),
        ])->values();
    }

    /** Tells the person and their manager an approved confirmation or extension. A "do not confirm" tells nobody. */
    private function tellDecided(HrProbationReview $review, User $person, User $actor): void
    {
        $message = match ($review->recommendation) {
            HrProbationReview::CONFIRM => ['Your probation is confirmed', 'Congratulations: your employment is confirmed from '.LeaveDesk::today()->format('j M Y').'.', $person->name.'\'s probation is confirmed'],
            HrProbationReview::EXTEND => ['Your probation is extended to '.$review->extend_to->format('j M Y'), 'Your manager or HR will talk you through what is expected before then.', $person->name.'\'s probation is extended to '.$review->extend_to->format('j M Y')],
            default => null,
        };

        if ($message === null) {
            return;
        }

        if ($person->is_active) {
            $person->notify(new HrNotice(HrNotice::PROBATION_DECIDED, $message[0], $message[1], route('hr.people.file', $person)));
        }

        $manager = $person->reports_to_id === null ? null : User::query()->find($person->reports_to_id);

        if ($manager !== null && $manager->is_active && $manager->id !== $actor->id) {
            $manager->notify(new HrNotice(HrNotice::PROBATION_DECIDED, $message[2], 'Approved by '.$actor->name.'.', route('hr.people.file', $person)));
        }
    }

    /** @return array<string, mixed> */
    private function facts(HrProbationReview $review): array
    {
        return [
            'user_id' => $review->user_id,
            'ends_on' => $review->ends_on->toDateString(),
            'recommendation' => $review->recommendation,
            'extend_to' => $review->extend_to?->toDateString(),
            'recommended_by' => $review->recommended_by,
            'status' => $review->status,
        ];
    }
}
