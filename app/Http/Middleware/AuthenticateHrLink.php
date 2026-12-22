<?php

namespace App\Http\Middleware;

use App\Demo\HrmsDemo;
use App\Hr\Integrations\ApiErrors;
use App\Hr\Links\LinkSigner;
use App\Models\HrLink;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates a call from a linked install (App\Hr\Links): the link key, the side called, the time, a random request
 * id and an HMAC-SHA256 signature over them, the HTTP method, the path called and the raw body, made with the link's
 * secret (LinkSigner), so a call signed for one endpoint is refused at another. The signature is compared in
 * constant time, a time more than five minutes off is refused, and a request id seen before on the link is refused as a
 * replay. A body over MAX_BODY bytes is refused before anything else. Every failure gets the same answer, so a caller
 * learns nothing about which part was wrong. Each link may make PER_MINUTE calls a minute. No staff session is used,
 * and nothing is taken at all inside the HRMS demo.
 */
final class AuthenticateHrLink
{
    public const LINK = 'hr_link';

    /** Whether the call was signed with the link's current secret rather than the one kept for an hour after a rotation. */
    public const CURRENT_SECRET = 'hr_link_current_secret';

    public const MAX_BODY = 1048576;

    public const PER_MINUTE = 300;

    /** How long a request id is remembered: longer than the time allowed for a call. */
    public const NONCE_MINUTES = 15;

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (HrmsDemo::active()) {
            return ApiErrors::response(404);
        }

        if (strlen($request->getContent()) > self::MAX_BODY) {
            return ApiErrors::response(400, 'The request is too large.');
        }

        $key = (string) $request->header(LinkSigner::HEADER_LINK, '');
        $side = (string) $request->header(LinkSigner::HEADER_SIDE, '');
        $time = (string) $request->header(LinkSigner::HEADER_TIME, '');
        $requestId = (string) $request->header(LinkSigner::HEADER_REQUEST, '');
        $signature = (string) $request->header(LinkSigner::HEADER_SIGNATURE, '');
        $refused = fn (): Response => ApiErrors::response(401, 'The call could not be verified.');

        if (preg_match('/^[a-z0-9]{40}$/', $key) !== 1 || ! array_key_exists($side, HrLink::SIDES) || preg_match('/^\d{1,12}$/', $time) !== 1
            || preg_match('/^[a-f0-9]{32}$/', $requestId) !== 1 || preg_match('/^[a-f0-9]{64}$/', $signature) !== 1) {
            return $refused();
        }

        $link = HrLink::query()->where('link_key', $key)->where('side', $side)->first();

        if (! $link instanceof HrLink) {
            return $refused();
        }

        $limited = 'hr-link|'.$link->id;

        if (RateLimiter::tooManyAttempts($limited, self::PER_MINUTE)) {
            return ApiErrors::response(429)->withHeaders(['Retry-After' => (string) RateLimiter::availableIn($limited)]);
        }

        RateLimiter::hit($limited, 60);

        $method = $request->getMethod();
        $path = '/'.$request->path();

        if (! LinkSigner::fresh((int) $time, now()->getTimestamp())
            || ! LinkSigner::matches($link->verifyingSecrets(), $signature, $method, $path, (int) $time, $requestId, $key, $side, $request->getContent())) {
            return $refused();
        }

        try {
            DB::table('hr_link_nonces')->insert(['link_id' => $link->id, 'request_id' => $requestId, 'seen_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            return $refused();
        }

        $link->forceFill(['last_contact_at' => now()])->saveQuietly();
        $request->attributes->set(self::LINK, $link);
        $request->attributes->set(self::CURRENT_SECRET, LinkSigner::matches([$link->secret], $signature, $method, $path, (int) $time, $requestId, $key, $side, $request->getContent()));
        $request->setUserResolver(fn () => null);

        return $next($request);
    }

    /** Forgets request ids older than NONCE_MINUTES; a call that old is refused by its time anyway. */
    public static function pruneNonces(): int
    {
        return DB::table('hr_link_nonces')->where('seen_at', '<', now()->subMinutes(self::NONCE_MINUTES))->delete();
    }
}
