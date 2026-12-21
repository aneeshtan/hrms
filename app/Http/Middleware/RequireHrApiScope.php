<?php

namespace App\Http\Middleware;

use App\Hr\Integrations\ApiErrors;
use App\Models\HrApiClient;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets an HR API request through only when its client holds the permission the route names (`hr.api.scope:read:people`).
 * Runs after AuthenticateHrApiClient; without a client it refuses as unauthenticated.
 */
final class RequireHrApiScope
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $client = $request->attributes->get(AuthenticateHrApiClient::CLIENT);

        if (! $client instanceof HrApiClient) {
            return ApiErrors::response(401, 'A valid API token is required.');
        }

        if (! $client->allows($scope)) {
            return ApiErrors::response(403, 'This client does not have the '.$scope.' permission.');
        }

        return $next($request);
    }
}
