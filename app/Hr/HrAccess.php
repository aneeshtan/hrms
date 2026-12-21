<?php

namespace App\Hr;

use App\Hr\Access\HrScopes;
use App\Hr\Access\Scope;
use App\Hr\Approvals\LeaveChain;
use App\Hr\Approvals\ManagerStep;
use App\Models\HrCompany;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;

/**
 * Who may do what in HR. Everyone on staff asks for their own leave; a reporting manager decides their direct reports'
 * requests; HR people see and decide for the people they look after, except leave HR asked for on someone's behalf,
 * which is their manager's to decide. Nobody decides their own request. While a manager is away their delegate decides
 * in their place, and so does the person a request was escalated to (App\Hr\Approvals\ManagerStep); where HR set
 * more than one approval step for the person's company, App\Hr\Approvals\LeaveChain decides who may act.
 *
 * "The people they look after" is the HR scope (HrScopes): the whole group for HR with no grants, otherwise the
 * countries, companies and branches their grants name. Holding Manage HR says only that someone does HR for somebody;
 * every check on a person, a company or a group-wide setting goes through the methods here.
 */
final class HrAccess
{
    public const PERMISSION = 'manage_hr';

    public function __construct(
        private readonly HrScopes $scopes,
        private readonly ManagerStep $managerStep,
        private readonly LeaveChain $chain,
    ) {}

    /** Does HR work for at least some people. Use managesPerson, managesCompany or managesGroup before acting. */
    public function manages(User $user): bool
    {
        return $this->scopes->isHr($user);
    }

    /** Does HR work for this person. */
    public function managesPerson(User $actor, User $person): bool
    {
        return $this->scopes->managed($actor)->covers($person);
    }

    /** Does HR work for this company or branch. A record with no company belongs to the whole group. */
    public function managesCompany(User $actor, HrCompany|int|null $company): bool
    {
        return $this->scopes->managed($actor)->coversCompany($company instanceof HrCompany ? $company->id : $company);
    }

    /** Does HR for the whole group: the only people who change settings and records that apply to everyone. */
    public function managesGroup(User $actor): bool
    {
        return $this->scopes->managed($actor)->isAll();
    }

    /** The people this person does HR work for. */
    public function managed(User $actor): Scope
    {
        return $this->scopes->managed($actor);
    }

    /** The people this person may read through HR work or a viewer grant (a country or general manager). */
    public function visible(User $actor): Scope
    {
        return $this->scopes->visible($actor);
    }

    /** Reads this person through HR work or a viewer grant. Their own reports are a separate rule (canRead). */
    public function sees(User $actor, User $person): bool
    {
        return $this->scopes->visible($actor)->covers($person);
    }

    /** Reads other people's HR records through a grant without doing HR work: a country or general manager. */
    public function isViewer(User $user): bool
    {
        return $this->scopes->isViewer($user);
    }

    /** May read this person's pay and bank details through HR work or a grant that opens pay. */
    public function seesPayOf(User $actor, User $person): bool
    {
        return $this->scopes->pay($actor)->covers($person);
    }

    /** @throws AuthorizationException */
    public function authorizePerson(User $actor, User $person): void
    {
        $this->managesPerson($actor, $person) || throw new AuthorizationException($person->name.' is outside the people you look after.');
    }

    /** @throws AuthorizationException */
    public function authorizeCompany(User $actor, HrCompany|int|null $company): void
    {
        $this->managesCompany($actor, $company) || throw new AuthorizationException('That company is outside the people you look after.');
    }

    /** @throws AuthorizationException */
    public function authorizeGroup(User $actor): void
    {
        $this->managesGroup($actor) || throw new AuthorizationException('Only HR for the whole group can change this.');
    }

    public function canDecide(User $actor, LeaveRequest $request): bool
    {
        if ($request->user_id === $actor->id || $request->user === null) {
            return false;
        }

        if ($this->chain->isChained($request)) {
            return $this->chain->canDecide($actor, $request);
        }

        $isManager = $request->user->reports_to_id === $actor->id;
        $standsIn = ! $isManager && $this->managerStep->standIn($actor, $request->user, ManagerStep::LEAVE, $request->id) !== null;
        $isTheirHr = $this->managesPerson($actor, $request->user);

        // Leave HR asked for on someone's behalf is the manager's to decide (or their stand-in's, never the one who
        // asked): HR only steps in when there is none, and never the one who asked.
        if ($request->isOnBehalf() && ! $isManager) {
            return $request->requested_by !== $actor->id && ($standsIn || (! $request->user->reportsTo?->is_active && $isTheirHr));
        }

        return $isManager || $standsIn || $isTheirHr;
    }

    /** May read this person's employee file and documents: the person, their manager, their HR and a viewer over them. */
    public function canRead(User $actor, User $person): bool
    {
        return $actor->id === $person->id || $person->reports_to_id === $actor->id || $this->sees($actor, $person);
    }

    /**
     * May open this person's private papers (a medical certificate, an expense receipt): the person, their reporting
     * manager and the HR who look after them. A viewer grant reads the employee file, never these.
     */
    public function canReadPrivate(User $actor, User $person): bool
    {
        return $actor->id === $person->id || $person->reports_to_id === $actor->id || $this->managesPerson($actor, $person);
    }

    /**
     * The people told about HR matters. Given the person a matter is about, only the HR people who look after them
     * (their HR partner first); with nobody given, everyone doing HR. Administrators hold every permission, so they
     * are told only when nobody else looks after the person.
     *
     * @return Collection<int, User>
     */
    public function hrPeople(bool $withAdministrators = false, ?User $about = null): Collection
    {
        return $this->scopes->hrPeopleFor($about, $withAdministrators);
    }

    /**
     * The HR people who look after a company or branch, for records that carry a company instead of a person.
     *
     * @return Collection<int, User>
     */
    public function hrPeopleForCompany(HrCompany|int|null $company, bool $withAdministrators = false): Collection
    {
        return $this->scopes->hrPeopleForCompany($company instanceof HrCompany ? $company->id : $company, $withAdministrators);
    }
}
