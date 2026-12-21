<?php

namespace App\Auth;

use App\Audit\AuditLogger;
use App\Models\User;
use App\Security\SameOriginUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Opens a staff session after the password and either the authenticator or a trusted browser.
 * The person lands on the HR Centre.
 * There is no remember-me login. The session still ends on idle time, the absolute limit, and a password change.
 */
final class StaffSignIn
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $context
     */
    public function establish(Request $request, User $user, string $method, array $context = []): RedirectResponse
    {
        $request->session()->forget(['auth.pending_user_id', 'auth.pending_since']);
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('auth.logged_in_at', now()->getTimestamp());

        $user->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ])->save();

        $this->audit->record('login_succeeded', $user, 'user', $user->id, context: ['method' => $method, ...$context]);

        $intended = (string) $request->session()->pull('url.intended', '');

        return redirect()->to(SameOriginUrl::allows($intended) ? $intended : route('hr.index'));
    }
}
