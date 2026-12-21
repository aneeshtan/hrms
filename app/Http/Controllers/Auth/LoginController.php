<?php

namespace App\Http\Controllers\Auth;

use App\Audit\AuditLogger;
use App\Auth\StaffSignIn;
use App\Auth\TrustedDevices;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LoginController extends Controller
{
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Checks the password. A browser that already passed the authenticator signs in here.
     * Every other browser continues to the authenticator. The password is never skipped.
     */
    public function store(LoginRequest $request, AuditLogger $audit, TrustedDevices $trustedDevices, StaffSignIn $signIn): RedirectResponse
    {
        $email = Str::lower($request->string('email')->toString());
        $user = User::query()->where('email', $email)->first();

        if (! $this->credentialsAreValid($user, $request->string('password')->toString())) {
            $audit->record('login_failed', null, 'user', $user?->id, context: ['email' => $email]);

            throw ValidationException::withMessages(['email' => 'The email or password is incorrect.']);
        }

        if ($user instanceof User) {
            $device = $trustedDevices->findUsable($user, $request);

            if ($device !== null) {
                $cookie = $trustedDevices->touch($device, $request);

                return $signIn->establish($request, $user, 'trusted_device', [
                    'trusted_device_id' => $device->id,
                ])->withCookie($cookie);
            }
        }

        $request->session()->regenerate();
        session(['auth.pending_user_id' => $user->id, 'auth.pending_since' => now()->getTimestamp()]);

        return to_route('two-factor.challenge');
    }

    public function destroy(Request $request, AuditLogger $audit): RedirectResponse
    {
        $audit->record('logout', $request->user(), 'user', $request->user()?->id);

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('login');
    }

    /**
     * Unknown emails, deactivated accounts and unfinished setups fail the same way. An account without a password
     * still costs one hash, so response time does not reveal which emails exist.
     */
    private function credentialsAreValid(?User $user, string $password): bool
    {
        if ($user?->password === null) {
            Hash::make($password);

            return false;
        }

        return Hash::check($password, $user->password) && $user->is_active && $user->hasCompletedSetup();
    }
}
