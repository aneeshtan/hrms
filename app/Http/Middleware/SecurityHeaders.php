<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

final class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();

        $response = $next($request);

        $headers = [
            'Content-Security-Policy' => implode('; ', [
                "default-src 'self'",
                "script-src 'self' 'nonce-{$nonce}'",
                "style-src 'self' 'nonce-{$nonce}' 'unsafe-inline' https://fonts.googleapis.com",
                "style-src-attr 'unsafe-inline'",
                "img-src 'self' data:",
                "font-src 'self' https://fonts.gstatic.com data:",
                "connect-src 'self'",
                "object-src 'none'",
                // Only our own documents may be framed (a stored scan or policy shown beside a form), and PDFs a page's
                // own script makes (blob: URLs).
                "frame-src 'self' blob:",
                "base-uri 'none'",
                "form-action 'self'",
                "frame-ancestors 'none'",
                ...($request->isSecure() ? ['upgrade-insecure-requests'] : []),
            ]),
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'X-Permitted-Cross-Domain-Policies' => 'none',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            // Location is off everywhere except the Attendance page, where a person clocks in from their phone and the
            // browser must be allowed to ask them for it.
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation='.($request->routeIs('hr.attendance.index') ? '(self)' : '()').', payment=(), usb=()',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ];

        if ($request->isSecure()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        foreach ($headers as $name => $value) {
            // Responses such as document downloads set stricter values of their own.
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        if ($request->user() !== null) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
