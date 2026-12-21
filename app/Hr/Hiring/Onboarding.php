<?php

namespace App\Hr\Hiring;

use App\Audit\AuditLogger;
use App\Auth\Permissions;
use App\Auth\Role;
use App\Hr\ChecklistKind;
use App\Hr\Checklists;
use App\Hr\EmployeeFiles;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Movements\Movements;
use App\Hr\Org\Organisation;
use App\Hr\Org\Pay;
use App\Hr\Org\Positions;
use App\Hr\Org\ReportingLines;
use App\Hr\Payroll\PayAccess;
use App\Models\EmployeeMovement;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrApplication;
use App\Models\HrCandidate;
use App\Models\HrOffer;
use App\Models\HrPosition;
use App\Models\HrReferralReward;
use App\Models\HrRequisition;
use App\Models\User;
use App\Team\Departments;
use App\Team\TeamActionDenied;
use App\Team\TeamMembers;
use Illuminate\Support\Facades\DB;

/**
 * The hand-off from an accepted offer to onboarding. The candidate's HRMS account is found by email, or
 * invited the way the Staff accounts page invites a member (no email is sent; HR passes on the one-time setup link). Their file
 * is then filled from the offer through the services that keep each part of it: place, joining and probation dates,
 * pay from the start date, manager and department. The onboarding checklist starts, the application is marked hired,
 * any referral reward is recorded and the requisition closes once its headcount is filled. Nothing is typed twice,
 * and running it again changes nothing. A requisition that is closed or already filled takes no more hires; its row is
 * locked while the hire is recorded so two hand-offs at once cannot both pass. Someone already employed (an internal
 * candidate) is not changed here: their move is prepared as a movement for a second person in HR to approve. Only HR
 * of the requisition's company whose access includes pay starts it (the joining pay comes from the offer), and the new
 * joiner is placed in the offer's company, or the requisition's when the offer names none. An existing account with
 * no employee file is taken over only by HR who already looks after that person. Someone employed in another company
 * of the group may be hired by the receiving company's HR: nothing of theirs changes until HR who looks after them
 * where they are now approves the movement. A new account gets a role that does HR work only when HR for the whole
 * group creates it. A requisition raised for a position fills a seat of it: at once for a new joiner, through the
 * movement for someone already employed.
 */
final class Onboarding
{
    /** Roles HR may give a new account without also managing staff accounts. */
    private const SENIOR_ROLES = [Role::Administrator];

    /** What an HR person who does not look after an existing account is told: never the account's name. */
    public const EXISTING_ACCOUNT_ELSEWHERE = 'An account with this email already exists. Ask HR for the whole group to onboard this person.';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly TeamMembers $team,
        private readonly Departments $departments,
        private readonly Organisation $organisation,
        private readonly EmployeeFiles $files,
        private readonly Pay $pay,
        private readonly ReportingLines $reporting,
        private readonly Checklists $checklists,
        private readonly Requisitions $requisitions,
        private readonly Pipeline $pipeline,
        private readonly Referrals $referrals,
        private readonly Movements $movements,
        private readonly Permissions $permissions,
        private readonly PayAccess $payAccess,
        private readonly Positions $positions,
    ) {}

    /** The offer onboarding starts from: the latest accepted one. */
    public function acceptedOffer(HrApplication $application): ?HrOffer
    {
        return $application->offers()->where('status', HrOffer::ACCEPTED)->with(['company', 'grade'])->first();
    }

    /** The existing account with the candidate's email, if any. */
    public function existingAccount(HrApplication $application): ?User
    {
        $email = mb_strtolower(trim((string) $application->candidate?->email));

        return $email === '' ? null : User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
    }

    /**
     * Roles HR may give a new account here: never a machine account, the administrator and executive roles only
     * by someone who also manages staff accounts (the administrator role only by an administrator), and a role that
     * does HR work only by HR for the whole group: such a role with no grant looks after the whole group.
     *
     * @return list<Role>
     */
    public function assignableRoles(User $actor): array
    {
        $managesGroup = $this->access->managesGroup($actor);

        return array_values(array_filter(Role::cases(), fn (Role $role): bool => ! $role->isMachine()
            && TeamMembers::mayAssign($role, $actor)
            && (! in_array($role, self::SENIOR_ROLES, true) || $actor->can('manage_team'))
            && ($managesGroup || ! $this->permissions->roleHas($role, HrAccess::PERMISSION))));
    }

    /**
     * Whether this HR person may hire the holder of an existing account: HR who looks after the person (for someone
     * with no company, HR for the whole group), or, for someone already employed elsewhere in the group, HR of the
     * receiving company, whose hire only prepares a movement for the person's own HR to approve. An administrator's
     * account only by an administrator.
     */
    public function mayTakeOver(User $actor, User $existing): bool
    {
        return ($this->access->managesPerson($actor, $existing) || $this->isEmployee($existing))
            && ($existing->role !== Role::Administrator || $actor->role === Role::Administrator);
    }

    /** Whether the hire is of someone employed in a part of the group this HR person does not look after. */
    public function isHireFromElsewhere(User $actor, User $existing): bool
    {
        return ! $this->access->managesPerson($actor, $existing) && $this->isEmployee($existing);
    }

    /** Whether this HR person may see and work with the pay of an offer: HR whose access includes the company's pay. */
    public function seesOfferPay(User $actor, HrOffer $offer): bool
    {
        return $this->payAccess->coversCompany($actor, $offer->company_id ?? $offer->application?->requisition?->company_id);
    }

    /** Whether the account already belongs to an employee: their file has a joining date. */
    public function isEmployee(User $person): bool
    {
        return EmployeeProfile::query()->where('user_id', $person->id)->whereNotNull('joined_on')->exists();
    }

    /**
     * Starts onboarding from the accepted offer. When the candidate's email matches an existing account, HR confirms
     * it is the right person by sending that account's id. For someone already employed nothing is written to their
     * file or pay here: the move to the new role is prepared as a movement that someone else in HR approves.
     *
     * @return array{user: User, created: bool, setup_url: string|null, reward: HrReferralReward|null, filled: bool, movement: EmployeeMovement|null}
     */
    public function start(HrApplication $application, ?Role $role, User $actor, ?int $confirmedAccountId = null): array
    {
        if (! $this->access->manages($actor)) {
            throw new LeaveDenied('Only HR starts onboarding.');
        }

        $requisitionCompanyId = $application->requisition()->value('company_id');
        $requisitionCompanyId = $requisitionCompanyId === null ? null : (int) $requisitionCompanyId;
        $this->access->authorizeCompany($actor, $requisitionCompanyId);

        if ($application->hired_user_id !== null || $application->stage === 'hired') {
            throw new LeaveDenied('Onboarding has already been started for this candidate.');
        }

        $offer = $this->acceptedOffer($application);

        if ($offer === null) {
            throw new LeaveDenied('Record the candidate\'s acceptance of an offer first.');
        }

        $this->access->authorizeCompany($actor, $offer->company_id ?? $requisitionCompanyId);

        if (! $this->payAccess->coversCompany($actor, $offer->company_id ?? $requisitionCompanyId)) {
            throw new LeaveDenied('Onboarding records the joining pay from the offer, and your HR access does not include pay. HR whose access includes pay starts it.');
        }

        $candidate = $application->candidate()->firstOrFail();
        $existing = $this->existingAccount($application);

        if ($existing !== null && ! $this->access->managesPerson($actor, $existing) && ! $this->isEmployee($existing)) {
            throw new LeaveDenied(self::EXISTING_ACCOUNT_ELSEWHERE);
        }

        if ($existing !== null && ! $this->mayTakeOver($actor, $existing)) {
            throw new LeaveDenied('This email belongs to an administrator\'s account. Only an administrator onboards it.');
        }

        if ($existing !== null && (! $existing->is_active || $existing->role?->isMachine())) {
            throw new LeaveDenied('The account '.$existing->email.' is disabled or is not a person\'s account. Enable it on the Staff accounts page, or use another email.');
        }

        if ($existing !== null && $confirmedAccountId !== $existing->id) {
            throw new LeaveDenied($candidate->email.' already belongs to '.$existing->name.'. Tick the box to confirm this is the person you are hiring, or correct the candidate\'s email.');
        }

        if ($existing === null && $role === null) {
            throw new LeaveDenied('Choose the role of the new account.');
        }

        if ($existing === null && ! in_array($role, $this->assignableRoles($actor), true)) {
            throw new LeaveDenied('You cannot give a new account the role '.$role->label().'. A role that does HR work, or an executive role, is given by HR for the whole group or on the Staff accounts page.');
        }

        return DB::transaction(function () use ($application, $offer, $candidate, $existing, $role, $actor): array {
            $requisition = HrRequisition::query()->lockForUpdate()->findOrFail($application->requisition_id);

            if (HrApplication::query()->lockForUpdate()->whereKey($application->id)->where(fn ($query) => $query->whereNotNull('hired_user_id')->orWhere('stage', 'hired'))->exists()) {
                throw new LeaveDenied('Onboarding has already been started for this candidate.');
            }

            $this->requisitions->assertHasPlace($requisition);

            $setupUrl = null;
            $movement = null;

            if ($existing !== null && $this->isEmployee($existing)) {
                $person = $existing;
                $movement = $this->raiseInternalMove($person, $offer, $requisition, $actor);
            } else {
                [$person, $setupUrl] = $this->fillNewFile($existing, $candidate, $role, $offer, $requisition, $actor);
            }

            $application->update(['hired_user_id' => $person->id]);
            $this->pipeline->record($application, 'hired', $movement === null ? 'Onboarding started' : 'Internal hire: movement waiting for approval', $actor);
            $reward = $this->referrals->recordFor($application, $person, $actor);
            $filled = $this->requisitions->closeIfFilled($requisition->refresh(), $actor);

            $this->audit->record('hr_onboarding_started', $actor, 'hr_application', $application->id, null, [
                'user_id' => $person->id,
                'account_created' => $existing === null,
                'offer_id' => $offer->id,
                'movement_id' => $movement?->id,
                'requisition_filled' => $filled,
            ]);

            return ['user' => $person, 'created' => $existing === null, 'setup_url' => $setupUrl, 'reward' => $reward, 'filled' => $filled, 'movement' => $movement];
        });
    }

    /**
     * A hire against a requisition raised for a position fills a seat of it. A seat that is no longer there (the
     * position was frozen, or filled another way, or the offer named another company) never stops the hire: it is
     * noted in the audit log and HR puts the person in a position from their file.
     */
    private function fillPosition(User $person, HrRequisition $requisition, User $actor): void
    {
        $position = $requisition->position_id === null ? null : HrPosition::query()->find($requisition->position_id);

        if ($position === null) {
            return;
        }

        try {
            $this->positions->assign($person, $position, $actor, approved: true);
        } catch (LeaveDenied $denied) {
            $this->audit->record('employee_position_not_filled', $actor, 'user', $person->id, null, ['position_id' => $position->id, 'reason' => $denied->getMessage()]);
        }
    }

    /**
     * Someone already employed moves into the role through a movement from the offer's start date, so the second
     * person rule of movements applies to their place, manager and pay.
     */
    private function raiseInternalMove(User $person, HrOffer $offer, HrRequisition $requisition, User $actor): EmployeeMovement
    {
        $fields = [
            'company_id' => $offer->company_id ?? $requisition->company_id,
            'grade_id' => $offer->grade_id,
            'designation' => $offer->designation,
            'employment_type' => $requisition->employment_type,
        ];

        $department = $requisition->department;

        if ($department !== null && ! $department->isArchived()) {
            $fields['department_id'] = $department->id;
        }

        $manager = $requisition->hiringManager;

        if ($manager !== null && $manager->id !== $person->id) {
            $fields['reports_to_id'] = $manager->id;
        }

        if ($requisition->position_id !== null && HrPosition::query()->whereKey($requisition->position_id)->where('status', HrPosition::OPEN)->exists()) {
            $fields[Movements::POSITION_FIELD] = $requisition->position_id;
        }

        $current = $this->movements->current($person);
        $changes = fn (array $keys): bool => collect($keys)->contains(fn (string $key): bool => array_key_exists($key, $fields) && (string) $fields[$key] !== (string) $current[$key]);

        $kind = match (true) {
            $this->movements->hasLeft($person) => 'rehire',
            $changes(['company_id', 'department_id']) => 'transfer',
            $changes(['grade_id']) => 'promotion',
            $changes(['designation', 'employment_type', 'reports_to_id']) => 'role_change',
            default => 'pay_change',
        };

        $pay = ['currency' => $offer->currency];

        foreach (EmployeeMovement::PAY_PARTS as $part) {
            $pay[$part] = $offer->{$part};
        }

        return $this->movements->raise($person, [
            'kind' => $kind,
            'effective_on' => $offer->start_on->toDateString(),
            'reason' => 'Internal hire: '.$requisition->title,
            'fields' => $fields,
            'pay' => $pay,
        ], $actor);
    }

    /**
     * A new joiner, or an account that never had an employee file: the file, pay, manager and checklist are filled
     * from the offer at once.
     *
     * @return array{0: User, 1: string|null}
     */
    private function fillNewFile(?User $existing, HrCandidate $candidate, ?Role $role, HrOffer $offer, HrRequisition $requisition, User $actor): array
    {
        $setupUrl = null;

        try {
            if ($existing === null) {
                $added = $this->team->add($candidate->name, mb_strtolower(trim($candidate->email)), $role, $actor);
                $person = $added['user'];
                $setupUrl = $added['setup_url'];
            } else {
                $person = $existing;
            }

            $department = $requisition->department;

            if ($department !== null && $person->department_id === null && ! $department->isArchived()) {
                $this->departments->move($person, $department, $actor);
            }

            $manager = $requisition->hiringManager;

            if ($manager !== null && $manager->id !== $person->id && $person->reports_to_id !== $manager->id) {
                $this->reporting->setReportsTo($person, $manager, $actor);
            }
        } catch (TeamActionDenied $denied) {
            throw new LeaveDenied($denied->getMessage(), previous: $denied);
        }

        $this->organisation->place($person, [
            'company_id' => $offer->company_id ?? $requisition->company_id,
            'grade_id' => $offer->grade_id,
            'designation' => $offer->designation,
            'employment_type' => $requisition->employment_type,
        ], $actor);

        if ($person->employeeProfile()->value('joined_on') === null) {
            $this->files->save($person, [
                'joined_on' => $offer->start_on->toDateString(),
                'probation_ends_on' => $offer->start_on->addMonths($offer->probation_months)->toDateString(),
            ], ['joined_on', 'probation_ends_on'], $actor);
        }

        $this->fillPosition($person, $requisition, $actor);

        $hasPay = EmployeePay::query()->where('user_id', $person->id)->whereDate('effective_on', $offer->start_on->toDateString())->exists();

        if (! $hasPay) {
            $this->pay->record($person, [
                'effective_on' => $offer->start_on->toDateString(),
                'currency' => $offer->currency,
                'basic' => $offer->basic,
                'housing' => $offer->housing,
                'transport' => $offer->transport,
                'other' => $offer->other,
                'reason' => 'Joining pay from the accepted offer',
            ], $actor);
        }

        $person->refresh();

        if (! $person->employeeTasks()->where('kind', ChecklistKind::Onboarding->value)->exists()) {
            $this->checklists->start($person, ChecklistKind::Onboarding, $actor);
        }

        return [$person, $setupUrl];
    }
}
