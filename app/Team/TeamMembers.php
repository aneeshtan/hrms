<?php

namespace App\Team;

use App\Audit\AuditLogger;
use App\Auth\Role;
use App\Auth\SetupLinks;
use App\Auth\TrustedDevices;
use App\Models\User;
use App\Models\UserSetupToken;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Adding, disabling and re-roling staff.
 *
 * A new member is only ever invited: the account is created without a password and a one-time setup link is issued, so
 * nobody but the person themselves ever knows their password or authenticator.
 */
final class TeamMembers
{
    /** Shown to a team manager who is not an administrator and tries to hand out the administrator role. */
    public const ADMINISTRATOR_ROLE_DENIED = 'Only an administrator can give someone the administrator or Quality Control (QC) role.';

    /** Shown to a team manager who is not an administrator and tries to change, disable, enable or remove such an account. */
    public const ADMINISTRATOR_MEMBER_DENIED = 'Only an administrator can change an administrator or Quality Control (QC) account.';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SetupLinks $setupLinks,
        private readonly TrustedDevices $trustedDevices,
    ) {}

    /**
     * Everyone who can sign in, machine accounts excluded.
     *
     * @return Collection<int, User>
     */
    public function directory(): Collection
    {
        return User::query()
            ->with(['staffProfile'])
            ->whereNot('role', Role::MachineService->value)
            ->where('is_active', true)
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array{user: User, setup_url: string} The setup link is shown to the administrator once and never stored.
     */
    public function add(string $name, string $email, Role $role, User $actor): array
    {
        if ($role->isMachine()) {
            throw new TeamActionDenied('Machine accounts are not added here.');
        }

        if (! self::mayAssign($role, $actor)) {
            throw new TeamActionDenied(self::ADMINISTRATOR_ROLE_DENIED);
        }

        $user = User::create([
            'name' => $name,
            'email' => $email,
            'role' => $role,
            'is_active' => true,
        ]);

        $this->audit->record('team_member_added', $actor, 'user', $user->id, after: [
            'name' => $user->name,
            'email' => $user->email,
            'role' => $role->value,
        ]);

        return ['user' => $user, 'setup_url' => $this->setupLinks->issue($user, $actor)];
    }

    /**
     * Whether this actor may hand out a role. Only an administrator gives the administrator role: it carries every
     * permission, so letting any team manager grant it would let them make an administrator of anyone, themselves
     * included. Quality Control reads almost everything the administrator does, so it is the administrator's to give too.
     */
    public static function mayAssign(Role $role, ?User $actor): bool
    {
        return ! in_array($role, [Role::Administrator, Role::QualityControl], true) || $actor?->role === Role::Administrator;
    }

    /**
     * Whether this actor may act on this member's account at all: only on a role they could hand out themselves, so a
     * team manager who is not an administrator never demotes, disables or removes an administrator.
     */
    public static function mayManage(User $member, ?User $actor): bool
    {
        return $member->role === null || self::mayAssign($member->role, $actor);
    }

    /** @throws TeamActionDenied */
    private function assertMayManage(User $member, User $actor): void
    {
        if (! self::mayManage($member, $actor)) {
            throw new TeamActionDenied(self::ADMINISTRATOR_MEMBER_DENIED);
        }
    }

    /**
     * One setup link for every active person who has not chosen a password and authenticator yet.
     * Anyone who already finished setup is left out: opening a new link replaces that password and authenticator.
     * Pending administrators are only included when an administrator asks, or the console does (no actor): a link
     * for an administrator resets that account's password and authenticator, so no other role may mint one.
     *
     * @return list<array{name: string, email: string, setup_url: string}>
     */
    public function issuePendingSetupLinks(?User $actor = null): array
    {
        $query = User::query()
            ->where('is_active', true)
            ->whereNot('role', Role::MachineService->value);

        if ($actor !== null && $actor->role !== Role::Administrator) {
            $query->whereNot('role', Role::Administrator->value);
        }

        $pending = $query
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->filter(fn (User $user): bool => ! $user->hasCompletedSetup())
            ->values();

        return DB::transaction(fn (): array => $pending->map(fn (User $user): array => [
            'name' => $user->name,
            'email' => $user->email,
            'setup_url' => $this->setupLinks->issue($user, $actor),
        ])->all());
    }

    /**
     * Swaps the role. Everything else is kept, and the new access applies on the member's next request.
     */
    public function changeRole(User $member, Role $role, User $actor): void
    {
        if ($member->is($actor)) {
            throw new TeamActionDenied('You cannot change your own role. Another administrator can change it.');
        }

        if ($role->isMachine()) {
            throw new TeamActionDenied('That role cannot be given to a person.');
        }

        if (! self::mayAssign($role, $actor)) {
            throw new TeamActionDenied(self::ADMINISTRATOR_ROLE_DENIED);
        }

        $this->assertMayManage($member, $actor);

        if ($member->role === $role) {
            throw new TeamActionDenied("{$member->name} already has the {$role->label()} role.");
        }

        if ($member->role === Role::Administrator && $this->isLastActiveAdministrator($member)) {
            throw new TeamActionDenied('This is the only active administrator. Give someone else the administrator role first.');
        }

        $previous = $member->role;
        $member->forceFill(['role' => $role])->save();

        $this->audit->record('team_member_role_changed', $actor, 'user', $member->id,
            before: ['role' => $previous?->value],
            after: ['role' => $role->value],
        );
    }

    /**
     * Disables a member who left: they cannot sign in and are no longer listed or offered anywhere, but everything they
     * did stays, under their name. Their sessions end at once.
     *
     * @return array{sessions: int}
     */
    public function disable(User $member, User $actor): array
    {
        if ($member->is($actor)) {
            throw new TeamActionDenied('You cannot disable your own account.');
        }
        if ($member->role === Role::Administrator) {
            throw new TeamActionDenied('Administrator accounts cannot be disabled here. Change the role first.');
        }
        $this->assertMayManage($member, $actor);
        if (! $member->is_active) {
            throw new TeamActionDenied($member->name.' is already disabled.');
        }

        $summary = DB::transaction(function () use ($member): array {
            $member->forceFill(['is_active' => false])->save();
            UserSetupToken::query()->whereBelongsTo($member)->delete();

            return ['sessions' => DB::table('sessions')->where('user_id', $member->id)->delete()];
        });

        $this->audit->record('team_member_disabled', $actor, 'user', $member->id, ['is_active' => true], $summary);

        return $summary;
    }

    /**
     * Ends every session the member has, on every device, without touching their password or account. Their trusted
     * devices are forgotten too, so the next sign-in asks for the authenticator code again.
     *
     * @return array{sessions: int, trusted_devices: int}
     */
    public function signOutEverywhere(User $member, User $actor): array
    {
        if ($member->is($actor)) {
            throw new TeamActionDenied('Use Sign out in your own menu to end your session.');
        }
        if ($member->role?->isMachine()) {
            throw new TeamActionDenied('A machine account does not sign in.');
        }
        if ($member->role === Role::Administrator && $actor->role !== Role::Administrator) {
            throw new TeamActionDenied('Only an administrator can sign out another administrator.');
        }

        $summary = DB::transaction(function () use ($member): array {
            $member->forceFill(['signed_out_at' => now()])->save();

            return [
                'sessions' => DB::table('sessions')->where('user_id', $member->id)->delete(),
                'trusted_devices' => $this->trustedDevices->revokeAll($member),
            ];
        });

        $this->audit->record('team_member_signed_out', $actor, 'user', $member->id, context: $summary);

        return $summary;
    }

    /** Brings a disabled member back: they can sign in again. */
    public function enable(User $member, User $actor): void
    {
        $this->assertMayManage($member, $actor);
        if ($member->is_active) {
            throw new TeamActionDenied($member->name.' is already active.');
        }
        $member->forceFill(['is_active' => true])->save();
        $this->audit->record('team_member_enabled', $actor, 'user', $member->id, ['is_active' => false], ['is_active' => true]);
    }

    /** @return Collection<int, User> Members who left. */
    public function disabled(): Collection
    {
        return User::query()->where('is_active', false)->whereNot('role', Role::MachineService->value)->orderBy('name')->get();
    }

    private function isLastActiveAdministrator(User $member): bool
    {
        return User::query()
            ->where('role', Role::Administrator->value)
            ->where('is_active', true)
            ->whereKeyNot($member->id)
            ->doesntExist();
    }
}
