<?php

namespace App\Auth;

use App\Audit\AuditLogger;
use App\Models\User;

/**
 * Changes a staff password and ends that account's other sessions.
 *
 * The current browser stays signed in only when the person changes their own password and the caller
 * refreshes the session timestamp afterwards. An administrator setting someone else's password signs that person out.
 */
final class AccountPasswords
{
    public function __construct(private readonly AuditLogger $audit, private readonly TrustedDevices $trustedDevices) {}

    public function change(User $user, string $password): void
    {
        $this->store($user, $password);
        $this->trustedDevices->revokeAll($user);
        $this->audit->record('password_changed', $user, 'user', $user->id);
    }

    public function reset(User $member, string $password, User $actor): void
    {
        $this->store($member, $password);
        $this->trustedDevices->revokeAll($member);
        $this->audit->record('password_reset', $actor, 'user', $member->id);
    }

    private function store(User $user, string $password): void
    {
        $user->forceFill([
            'password' => $password,
            'password_changed_at' => now(),
        ])->save();
    }
}
