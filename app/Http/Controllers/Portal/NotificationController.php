<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Portal\NotificationBell;
use App\Security\SameOriginUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** A person's own notifications from the bell: opening one marks it read and goes where it points. */
class NotificationController extends Controller
{
    public function index(Request $request, NotificationBell $bell): JsonResponse
    {
        return response()->json([
            'user_id' => (int) $request->user()->id,
            ...$bell->for($request->user()),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function open(Request $request, string $notification): RedirectResponse
    {
        $found = $request->user()->notifications()->whereKey($notification)->firstOrFail();
        $found->markAsRead();
        $url = (string) ($found->data['url'] ?? '');

        // Checked against the configured application URL, not the request host, so a forged Host
        // header cannot send the person to another site.
        return SameOriginUrl::allows($url) ? redirect()->to($url) : redirect()->route('portal.home');
    }

    public function readAll(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return back();
    }
}
