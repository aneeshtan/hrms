<?php

namespace App\Auth;

use App\Audit\AuditLogger;
use App\Models\User;
use App\Models\UserSetupToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One-time account setup links. Only a SHA-256 hash of the token is stored; issuing a link revokes older ones.
 * The link leads to choosing a new password and enrolling a new authenticator, so it also serves as account recovery.
 */
final class SetupLinks
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly int $lifetimeHours,
    ) {}

    public function issue(User $user, ?User $issuer = null): string
    {
        $token = Str::random(64);

        DB::transaction(function () use ($user, $issuer, $token): void {
            UserSetupToken::query()
                ->whereBelongsTo($user)
                ->whereNull('used_at')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            UserSetupToken::create([
                'user_id' => $user->id,
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addHours($this->lifetimeHours),
                'created_by' => $issuer?->id,
            ]);
        });

        $this->audit->record('setup_link_issued', $issuer, 'user', $user->id, context: ['expires_in_hours' => $this->lifetimeHours]);

        return route('setup.show', ['token' => $token]);
    }

    public function find(string $token): ?UserSetupToken
    {
        if (preg_match('/^[A-Za-z0-9]{64}$/D', $token) !== 1) {
            return null;
        }

        $setupToken = UserSetupToken::query()->with('user')->where('token_hash', hash('sha256', $token))->first();

        return $setupToken?->isUsable() && $setupToken->user?->is_active ? $setupToken : null;
    }

    /**
     * Marks the link used. Returns false when another request used it first or it expired or was revoked meanwhile.
     */
    public function consume(UserSetupToken $setupToken): bool
    {
        return UserSetupToken::query()
            ->whereKey($setupToken->id)
            ->whereNull('used_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->update(['used_at' => now()]) === 1;
    }
}
