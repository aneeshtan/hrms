<?php

namespace App\Http\Controllers;

use App\Auth\AccountPasswords;
use App\Auth\TrustedDevices;
use App\Http\Requests\UpdateAccountPasswordRequest;
use Illuminate\Http\RedirectResponse;

class AccountPasswordController extends Controller
{
    /**
     * Replaces the signed-in person's password. This browser stays signed in under a new session id, the old one is
     * destroyed so a copied cookie stops working, and every other session ends on its next request because it began
     * before the change (EnsureStaffSession).
     */
    public function update(UpdateAccountPasswordRequest $request, AccountPasswords $passwords, TrustedDevices $trustedDevices): RedirectResponse
    {
        $user = $request->user();
        $passwords->change($user, $request->string('password')->toString());
        $request->session()->regenerate(true);
        $request->session()->put('auth.logged_in_at', $user->password_changed_at?->getTimestamp());

        return redirect()->to(route('portal.home').'#settings')
            ->with('status', 'Your password was changed. You stay signed in here. Other browsers will need to sign in again.')
            ->withCookie($trustedDevices->forgetCookie());
    }
}
