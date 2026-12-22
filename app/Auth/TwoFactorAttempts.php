<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Counts wrong authenticator and recovery codes per account across sessions and addresses.
 *
 * The per-minute throttle only slows one browser down. This counter stops someone who holds the password from
 * guessing codes for days: the count is kept for 24 hours from the first wrong code, and once it reaches the limit
 * the code step is refused for that account, even after a fresh password step, until those 24 hours are over. Only a
 * correct code clears it.
 */
final class TwoFactorAttempts
{
    public const MAX_FAILURES = 10;

    public const LOCKED_MESSAGE = 'Too many wrong codes for this account. Signing in is paused for up to 24 hours from the first wrong code.';

    private const TTL_SECONDS = 86400;

    /**
     * Records a wrong code and reports whether the account has now reached the limit.
     */
    public function recordFailure(User $user): bool
    {
        $key = $this->key($user);
        Cache::add($key, 0, self::TTL_SECONDS);

        return (int) Cache::increment($key) >= self::MAX_FAILURES;
    }

    /**
     * Whether the account used up its wrong codes for the current 24 hours, so no code may be tried.
     */
    public function isLocked(User $user): bool
    {
        return (int) Cache::get($this->key($user), 0) >= self::MAX_FAILURES;
    }

    public function reset(User $user): void
    {
        Cache::forget($this->key($user));
    }

    private function key(User $user): string
    {
        return 'two-factor-failures:'.$user->id;
    }
}
