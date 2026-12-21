<?php

namespace App\Http\Middleware;

use App\Demo\HrmsDemo;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the HRMS demo (App\Demo\HrmsDemo) and the live system apart. Outside the demo its pages are not found. Inside
 * it, the password sign-in page gives way to the page where a visitor chooses who to sign in as, a database that has
 * not been built yet is said plainly, and no page is offered to search engines.
 */
class HrmsDemoGate
{
    /** @param  Closure(Request): (Response)  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $name = (string) $request->route()?->getName();
        $isDemoPage = str_starts_with($name, 'demo.hrms.');

        if (! HrmsDemo::active()) {
            // Switched off, the demo's address serves nothing at all, rather than the live system under another path.
            abort_if($isDemoPage || HrmsDemo::requested(), 404);

            return $next($request);
        }

        if (! HrmsDemo::isBuilt()) {
            return response()->view('demo.hrms-not-ready', status: 503);
        }

        // The demo has one way in: its own front door. Password sign-in would walk past an access code.
        if ($request->user() === null && ! $isDemoPage && ($request->is('login', 'two-factor-challenge') || $name === 'login')) {
            return redirect()->route('demo.hrms.enter');
        }

        $response = $next($request);
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
