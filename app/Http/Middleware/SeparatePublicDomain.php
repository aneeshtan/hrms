<?php

namespace App\Http\Middleware;

use App\Security\PublicDomain;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps outsiders and staff on their own addresses once a public domain is set (PublicDomain).
 *
 * On the public domain only the public pages answer; the staff sign-in, the HR pages and the APIs are not found, and
 * every link and redirect those pages make stays on the public domain. On the staff address, a public page's link is
 * sent on to the public domain, so the staff address is never where an outsider ends up.
 */
final class SeparatePublicDomain
{
    public function handle(Request $request, Closure $next): Response
    {
        $publicHost = PublicDomain::host();
        if ($publicHost === null) {
            return $next($request);
        }

        $isPublicPage = PublicDomain::isPublicRoute($request->route()?->getName());

        if (strtolower($request->getHost()) === $publicHost) {
            abort_unless($isPublicPage, 404);
            // Generated links are pinned to the configured public origin, never to the Host header.
            URL::forceRootUrl((string) PublicDomain::origin());

            return $next($request);
        }

        if ($isPublicPage) {
            abort_unless($request->isMethod('GET') || $request->isMethod('HEAD'), 404);

            return redirect()->away(PublicDomain::origin().$request->getRequestUri());
        }

        return $next($request);
    }
}
