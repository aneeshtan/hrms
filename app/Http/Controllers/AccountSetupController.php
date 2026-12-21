<?php

namespace App\Http\Controllers;

use App\Audit\AuditLogger;
use App\Auth\SetupLinks;
use App\Auth\TrustedDevices;
use App\Auth\TwoFactor;
use App\Http\Requests\ConfirmTwoFactorRequest;
use App\Http\Requests\SetupPasswordRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * One-time account setup: choose a password, connect an authenticator app, then save recovery codes.
 * Nothing is saved to the account until the authenticator code is confirmed, and the link is consumed in the same transaction.
 */
class AccountSetupController extends Controller
{
    public function __construct(
        private readonly SetupLinks $setupLinks,
        private readonly TwoFactor $twoFactor,
        private readonly TrustedDevices $trustedDevices,
    ) {}

    public function show(string $token): View|Response
    {
        $setupToken = $this->setupLinks->find($token);

        if ($setupToken === null) {
            return $this->invalidLink();
        }

        return view('setup.password', ['token' => $token, 'user' => $setupToken->user]);
    }

    public function storePassword(SetupPasswordRequest $request, string $token): RedirectResponse|Response
    {
        if ($this->setupLinks->find($token) === null) {
            return $this->invalidLink();
        }

        session([
            'setup.two_factor_secret' => $this->secretForSetup($token),
            'setup.token_hash' => hash('sha256', $token),
            'setup.password_hash' => Hash::make($request->string('password')->toString()),
        ]);

        return to_route('setup.two-factor', ['token' => $token]);
    }

    public function showTwoFactor(string $token): View|RedirectResponse|Response
    {
        $setupToken = $this->setupLinks->find($token);

        if ($setupToken === null) {
            return $this->invalidLink();
        }

        if (! $this->passwordStepCompletedFor($token)) {
            return to_route('setup.show', ['token' => $token]);
        }

        $secret = (string) session('setup.two_factor_secret');

        return view('setup.two-factor', [
            'token' => $token,
            'secret' => $secret,
            'qrCode' => $this->twoFactor->qrCodeDataUri($setupToken->user->email, $secret),
        ]);
    }

    public function confirmTwoFactor(ConfirmTwoFactorRequest $request, string $token, AuditLogger $audit): RedirectResponse|Response
    {
        $setupToken = $this->setupLinks->find($token);

        if ($setupToken === null) {
            return $this->invalidLink();
        }

        if (! $this->passwordStepCompletedFor($token)) {
            return to_route('setup.show', ['token' => $token]);
        }

        $secret = (string) session('setup.two_factor_secret');
        $timestep = $this->twoFactor->acceptedTimestep($secret, $request->string('code')->toString());

        if ($timestep === null) {
            throw ValidationException::withMessages(['code' => 'That code is not valid. Check the time on your phone and try again.']);
        }

        $user = $setupToken->user;
        $recoveryCodes = $this->twoFactor->generateRecoveryCodes();

        $completed = DB::transaction(function () use ($setupToken, $user, $secret, $timestep, $recoveryCodes): bool {
            if (! $this->setupLinks->consume($setupToken)) {
                return false;
            }

            $user->forceFill([
                'password' => session('setup.password_hash'),
                'password_changed_at' => now(),
                'two_factor_secret' => $secret,
                'two_factor_confirmed_at' => now(),
                'two_factor_last_timestep' => $timestep,
                'two_factor_recovery_codes' => $this->twoFactor->hashRecoveryCodes($recoveryCodes),
            ])->save();

            $this->trustedDevices->revokeAll($user);

            return true;
        });

        if (! $completed) {
            return $this->invalidLink();
        }

        session()->forget(['setup.token_hash', 'setup.password_hash', 'setup.two_factor_secret']);
        $audit->record('account_setup_completed', $user, 'user', $user->id);

        return to_route('setup.complete')->with('setup.recovery_codes', $recoveryCodes);
    }

    /**
     * Shows the recovery codes once, on the request right after setup completes.
     */
    public function complete(): View|RedirectResponse
    {
        $recoveryCodes = session('setup.recovery_codes');

        if (! is_array($recoveryCodes)) {
            return to_route('login');
        }

        return view('setup.recovery-codes', ['recoveryCodes' => $recoveryCodes]);
    }

    /**
     * Keeps the key this browser already received for this link, so going back to the password step
     * does not silently replace the authenticator entry the person has just scanned.
     */
    private function secretForSetup(string $token): string
    {
        $secret = session('setup.two_factor_secret');
        $isSameLink = hash_equals((string) session('setup.token_hash', ''), hash('sha256', $token));

        return $isSameLink && is_string($secret) && $secret !== '' ? $secret : $this->twoFactor->generateSecret();
    }

    private function passwordStepCompletedFor(string $token): bool
    {
        return hash_equals((string) session('setup.token_hash', ''), hash('sha256', $token))
            && session()->has('setup.password_hash')
            && session()->has('setup.two_factor_secret');
    }

    private function invalidLink(): Response
    {
        return response()->view('setup.invalid-link', status: 410);
    }
}
