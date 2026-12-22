<?php

namespace App\Hr\Rewards;

use App\Auth\Role;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Models\HrCompany;
use App\Models\User;
use App\Notifications\HrNotice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Segregation of duties for rewards and payroll: whoever prepares a range set, a compensation review, a bonus run, a
 * letter or a payroll run never approves it. Someone else in HR does, and they are told in the bell.
 *
 * Given what the matter is about (a person, or a company with its branches), the approver is another HR person who
 * looks after it; when there is none, HR for the whole group; and when there is none of those either, an
 * administrator. With nothing given, the matter is group-wide and anyone else in HR may approve, as before.
 */
final class SecondPerson
{
    public function __construct(private readonly HrAccess $access) {}

    /**
     * Refuses unless the actor holds Manage HR, did not prepare the thing, is not the person it is about and, when a
     * subject is given, looks after it.
     */
    public function assertMayApprove(?int $preparedBy, User $actor, string $what, User|HrCompany|int|null $about = null, bool $group = false): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        if ($preparedBy !== null && $preparedBy === $actor->id) {
            throw new LeaveDenied('You prepared '.$what.', so someone else in HR, or an administrator, approves it.');
        }

        if ($this->isAbout($actor, $about)) {
            throw new LeaveDenied('This is about you, so someone else in HR, or an administrator, approves '.$what.'.');
        }

        if (! $this->looksAfter($actor, $about, $group)) {
            throw new LeaveDenied('HR who looks after '.$this->subjectName($about).' approves '.$what.'.');
        }
    }

    public function mayApprove(?int $preparedBy, User $actor, User|HrCompany|int|null $about = null, bool $group = false): bool
    {
        return $this->access->manages($actor) && ($preparedBy === null || $preparedBy !== $actor->id) && ! $this->isAbout($actor, $about) && $this->looksAfter($actor, $about, $group);
    }

    /**
     * The people asked to approve: another HR person who looks after the subject; else HR for the whole group; else the
     * administrators. With no subject, the others in HR, or the administrators when the maker is the only one.
     *
     * @param  bool  $group  The matter is the whole group's (a run with no company): only HR for the whole group approves.
     * @return Collection<int, User>
     */
    public function approvers(User $maker, User|HrCompany|int|null $about = null, bool $group = false): Collection
    {
        $others = fn (Collection $people): Collection => $people
            ->reject(fn (User $user): bool => $user->id === $maker->id || ($about instanceof User && $user->id === $about->id))
            ->values();

        if ($about === null && ! $group) {
            $holders = $others($this->access->hrPeople(withAdministrators: true));
            $dedicated = $holders->reject(fn (User $user): bool => $user->role === Role::Administrator);

            return ($dedicated->isNotEmpty() ? $dedicated : $holders)->values();
        }

        $everyone = $this->access->hrPeople(withAdministrators: true);
        $near = match (true) {
            $about instanceof User => $this->access->hrPeople(about: $about),
            $about !== null => $this->access->hrPeopleForCompany($about),
            default => collect(),
        };
        $near = $others($near)->reject(fn (User $user): bool => $user->role === Role::Administrator);

        if ($near->isNotEmpty()) {
            return $near;
        }

        $groupHr = $others($everyone)->filter(fn (User $user): bool => $user->role !== Role::Administrator && $this->access->managesGroup($user));

        if ($groupHr->isNotEmpty()) {
            return $groupHr->values();
        }

        return $others($everyone)->filter(fn (User $user): bool => $user->role === Role::Administrator)->values();
    }

    /** Tells the possible approvers in the bell that something waits for them. Never carries an amount. */
    public function ask(User $maker, string $title, string $url, User|HrCompany|int|null $about = null, bool $group = false): void
    {
        foreach ($this->approvers($maker, $about, $group) as $approver) {
            $approver->notify(new HrNotice(HrNotice::REWARDS_APPROVAL, $title, 'Prepared by '.$maker->name.'. Someone other than them approves it.', $url));
        }
    }

    /** Whether the matter is about the actor themselves: nobody approves their own pay-out, loan or letter. */
    private function isAbout(User $actor, User|HrCompany|int|null $about): bool
    {
        return $about instanceof User && $about->id === $actor->id;
    }

    private function looksAfter(User $actor, User|HrCompany|int|null $about, bool $group): bool
    {
        return match (true) {
            $about instanceof User => $this->access->managesPerson($actor, $about),
            $about !== null => $this->access->managesCompany($actor, $about),
            $group => $this->access->managesGroup($actor),
            default => true,
        };
    }

    private function subjectName(User|HrCompany|int|null $about): string
    {
        return match (true) {
            $about instanceof User => $about->name,
            $about instanceof HrCompany => $about->name,
            $about !== null => (string) (HrCompany::query()->whereKey($about)->value('name') ?? 'the company'),
            default => 'the whole group',
        };
    }
}
