<?php

namespace App\Http\Middleware;

use App\Hr\Integrations\ApiErrors;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives every HR API answer the same shape and keeps it out of caches. Errors raised anywhere on the way (an unknown
 * address, a limit reached, a validation failure, a server error) come back as {"error": {"code", "message"}}, with the
 * fields that failed when there are any.
 */
final class ShapeHrApiResponses
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');
        $response = $next($request);

        if ($response->getStatusCode() >= 400 && ! ($response instanceof JsonResponse && is_array($response->getData(true)['error'] ?? null))) {
            $data = $response instanceof JsonResponse ? (array) $response->getData(true) : [];
            $status = $response->getStatusCode();
            $message = in_array($status, [400, 403, 422], true) && is_string($data['message'] ?? null) ? $data['message'] : null;
            $shaped = ApiErrors::response($status, $message, is_array($data['errors'] ?? null) ? $data['errors'] : null);

            foreach (['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset', 'WWW-Authenticate', 'Allow'] as $header) {
                if ($response->headers->has($header)) {
                    $shaped->headers->set($header, (string) $response->headers->get($header));
                }
            }

            $response = $shaped;
        }

        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
