<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Counts wrong authenticator and recovery codes per account across sessions and addresses.
 *
 * The per-minute throttle only slows one browser down. This counter stops someone who holds the password from
 * guessing codes for days: after the limit the sign-in must start again from the password, which has its own limit.
 */
final class TwoFactorAttempts
{
    public const MAX_FAILURES = 10;

    private const TTL_SECONDS = 86400;

    /**
     * Records a wrong code and reports whether the account has now reached the limit.
     */
    public function recordFailure(User $user): bool
    {
        $key = $this->key($user);
        Cache::add($key, 0, self::TTL_SECONDS);
        $failures = (int) Cache::increment($key);

        if ($failures < self::MAX_FAILURES) {
            return false;
        }

        $this->reset($user);

        return true;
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
