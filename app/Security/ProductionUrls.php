<?php

namespace App\Security;

use Illuminate\Support\Facades\URL;

/**
 * Pins generated links to the configured application URL in production.
 *
 * Without this, a request that arrives with a forged Host header makes password-setup links,
 * tracking links and post-login redirects point at the attacker's host.
 */
final class ProductionUrls
{
    public static function apply(): void
    {
        if (! app()->isProduction()) {
            return;
        }

        URL::forceHttps();

        $root = rtrim((string) config('app.url'), '/');

        if (filter_var($root, FILTER_VALIDATE_URL) !== false) {
            URL::forceRootUrl($root);
        }
    }
}
