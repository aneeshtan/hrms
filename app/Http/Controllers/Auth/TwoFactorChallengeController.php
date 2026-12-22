<?php

namespace App\Http\Controllers\Auth;

use App\Audit\AuditLogger;
use App\Auth\OfficeNetwork;
use App\Auth\StaffSignIn;
use App\Auth\TrustedDevices;
use App\Auth\TwoFactor;
use App\Auth\TwoFactorAttempts;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\TwoFactorChallengeRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TwoFactorChallengeController extends Controller
{
    private const PASSWORD_STEP_SECONDS = 300;

    public function create(Request $request, OfficeNetwork $office, TrustedDevices $trustedDevices, TwoFactorAttempts $attempts): View|RedirectResponse
    {
        $user = $this->pendingUser();

        if ($user === null) {
            return to_route('login')->with('status', 'Please sign in again.');
        }

        if ($attempts->isLocked($user)) {
            return $this->refuseLocked($request);
        }

        $onOfficeNetwork = $office->contains($request->ip());

        return view('auth.two-factor-challenge', [
            'onOfficeNetwork' => $onOfficeNetwork,
            'trustDays' => $trustedDevices->lifetimeDays($onOfficeNetwork),
        ]);
    }

    public function store(TwoFactorChallengeRequest $request, TwoFactor $twoFactor, TwoFactorAttempts $attempts, AuditLogger $audit, TrustedDevices $trustedDevices, StaffSignIn $signIn): RedirectResponse
    {
        $user = $this->pendingUser();

        if ($user === null) {
            return to_route('login')->with('status', 'Please sign in again.');
        }

        if ($attempts->isLocked($user)) {
            return $this->refuseLocked($request);
        }

        $usedRecoveryCode = $request->filled('recovery_code');
        $method = $usedRecoveryCode ? 'recovery_code' : 'authenticator';
        $accepted = $usedRecoveryCode
            ? $twoFactor->useRecoveryCode($user, $request->string('recovery_code')->toString())
            : $twoFactor->verify($user, $request->string('code')->toString());

        if (! $accepted) {
            $audit->record('two_factor_failed', null, 'user', $user->id, context: ['method' => $method]);

            if ($attempts->recordFailure($user)) {
                $audit->record('two_factor_locked', null, 'user', $user->id, context: ['failures' => TwoFactorAttempts::MAX_FAILURES]);

                return $this->refuseLocked($request);
            }

            throw ValidationException::withMessages([$usedRecoveryCode ? 'recovery_code' : 'code' => 'That code is not valid. Try again.']);
        }

        $attempts->reset($user);
        $redirect = $signIn->establish($request, $user, $method);

        if ($usedRecoveryCode) {
            $trustedDevices->revokeAll($user);
            $remaining = $twoFactor->remainingRecoveryCodes($user);

            return $redirect
                ->with('status', "You signed in with a recovery code. {$remaining} recovery ".Str::plural('code', $remaining).' left.')
                ->withCookie($trustedDevices->forgetCookie());
        }

        if ($request->boolean('trust_device')) {
            return $redirect->withCookie($trustedDevices->remember($user, $request));
        }

        return $redirect;
    }

    /**
     * Ends the pending sign-in of an account that used up its wrong codes for the day.
     */
    private function refuseLocked(Request $request): RedirectResponse
    {
        $request->session()->forget(['auth.pending_user_id', 'auth.pending_since']);

        return to_route('login')->with('status', TwoFactorAttempts::LOCKED_MESSAGE);
    }

    /**
     * The account whose password was checked in the last five minutes, if it may still sign in.
     */
    private function pendingUser(): ?User
    {
        $userId = session('auth.pending_user_id');
        $passwordCheckedAt = (int) session('auth.pending_since', 0);

        if ($userId === null || now()->getTimestamp() - $passwordCheckedAt > self::PASSWORD_STEP_SECONDS) {
            return null;
        }

        $user = User::query()->find($userId);

        return $user?->is_active && $user->hasCompletedSetup() ? $user : null;
    }
}
