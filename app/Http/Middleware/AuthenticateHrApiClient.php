<?php

namespace App\Http\Middleware;

use App\Hr\Integrations\ApiClients;
use App\Hr\Integrations\ApiErrors;
use App\Models\HrApiClient;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates an HR API client (App\Hr\Integrations\ApiClients) by the Bearer token in the Authorization header.
 * A token in the address is refused, so it never lands in a server or proxy log. A missing, wrong, expired or revoked
 * token gets the same answer. Each client may make PER_MINUTE calls a minute (the address limit before this one only
 * slows token guessing). The client, and the data scope it reaches, are kept on the request; no staff session is
 * started or used.
 */
final class AuthenticateHrApiClient
{
    public const CLIENT = 'hr_api_client';

    public const SCOPE = 'hr_api_scope';

    /** Calls one client may make in a minute, whatever address they come from. */
    public const PER_MINUTE = 120;

    /** Query parameters that look like a credential: refused outright. */
    private const CREDENTIAL_PARAMETERS = ['token', 'access_token', 'api_key', 'apikey', 'key', 'bearer'];

    public function __construct(private readonly ApiClients $clients) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        foreach (self::CREDENTIAL_PARAMETERS as $parameter) {
            if ($request->query->has($parameter)) {
                return ApiErrors::response(400, 'Send the token in the Authorization header, never in the address.');
            }
        }

        $plain = '';

        if (preg_match('/^Bearer\s+(\S+)$/i', (string) $request->header('Authorization', ''), $matches) === 1) {
            $plain = $matches[1];
        }

        $client = $this->clients->resolve($plain, $request->ip());

        if (! $client instanceof HrApiClient) {
            return ApiErrors::response(401, 'A valid API token is required.')->withHeaders(['WWW-Authenticate' => 'Bearer']);
        }

        $limited = 'hr-api-client|'.$client->id;

        if (RateLimiter::tooManyAttempts($limited, self::PER_MINUTE)) {
            return ApiErrors::response(429)->withHeaders(['Retry-After' => (string) RateLimiter::availableIn($limited), 'X-RateLimit-Limit' => (string) self::PER_MINUTE, 'X-RateLimit-Remaining' => '0']);
        }

        RateLimiter::hit($limited, 60);

        $request->attributes->set(self::CLIENT, $client);
        $request->attributes->set(self::SCOPE, $this->clients->dataScope($client));
        $request->setUserResolver(fn () => null);

        $response = $next($request);
        $response->headers->set('X-RateLimit-Limit', (string) self::PER_MINUTE);
        $response->headers->set('X-RateLimit-Remaining', (string) RateLimiter::remaining($limited, self::PER_MINUTE));

        return $response;
    }
}
