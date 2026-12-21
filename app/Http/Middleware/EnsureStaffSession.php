<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureStaffSession
{
    /**
     * Ends the session unless it came through the two-factor challenge, the account is active and set up,
     * the password has not changed and nobody signed the person out everywhere since sign-in, and the session is younger than the absolute limit.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $this->sessionIsValid($user, (int) session('auth.logged_in_at', 0))) {
            return $next($request);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Your session has ended. Sign in again.'], 401);
        }

        return to_route('login')->with('status', 'Your session has ended. Please sign in again.');
    }

    private function sessionIsValid(User $user, int $loggedInAt): bool
    {
        $maximumAgeSeconds = (int) config('hr.auth.absolute_session_minutes') * 60;

        return $user->is_active
            && $user->hasCompletedSetup()
            && $loggedInAt > 0
            && now()->getTimestamp() - $loggedInAt <= $maximumAgeSeconds
            && ($user->password_changed_at === null || $user->password_changed_at->getTimestamp() <= $loggedInAt)
            && ($user->signed_out_at === null || $user->signed_out_at->getTimestamp() < $loggedInAt);
    }
}
