<?php

namespace App\Http\Middleware;

use App\Auth\MachineTokens;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates a Bearer machine token for a required ability. Staff session auth is not used on these routes.
 * The resolved token record (never the plain value) is kept on the request as the TOKEN_ATTRIBUTE attribute.
 */
final class AuthenticateMachineToken
{
    public const TOKEN_ATTRIBUTE = 'machine_api_token';

    public function __construct(private readonly MachineTokens $tokens) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $ability): Response
    {
        $header = (string) $request->header('Authorization', '');
        $plain = '';
        if (preg_match('/^Bearer\s+(\S+)$/i', $header, $matches) === 1) {
            $plain = $matches[1];
        }

        $token = $this->tokens->resolveToken($plain, $ability);
        $user = $token?->user;
        if ($user === null) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $request->attributes->set(self::TOKEN_ATTRIBUTE, $token);
        $request->setUserResolver(fn () => $user);

        return $next($request);
    }
}
