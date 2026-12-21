<?php

namespace App\Http\Controllers;

use App\Auth\AccountPasswords;
use App\Auth\TrustedDevices;
use App\Http\Requests\UpdateAccountPasswordRequest;
use Illuminate\Http\RedirectResponse;

class AccountPasswordController extends Controller
{
    /**
     * Replaces the signed-in person's password. This browser stays signed in; every other session ends.
     */
    public function update(UpdateAccountPasswordRequest $request, AccountPasswords $passwords, TrustedDevices $trustedDevices): RedirectResponse
    {
        $user = $request->user();
        $passwords->change($user, $request->string('password')->toString());
        $request->session()->put('auth.logged_in_at', $user->password_changed_at?->getTimestamp());

        return redirect()->to(route('portal.home').'#settings')
            ->with('status', 'Your password was changed. You stay signed in here. Other browsers will need to sign in again.')
            ->withCookie($trustedDevices->forgetCookie());
    }
}
