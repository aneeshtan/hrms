<?php

namespace App\Security;

use Illuminate\Validation\ValidationException;

/**
 * The public address outsiders use (HR_PUBLIC_URL, e.g. https://verify.example.com), kept apart from the staff
 * address in APP_URL. Once it is set, the public pages (an HR letter's verification page) are served only there, and
 * the staff address stops serving them. Unset, the public pages do not exist.
 */
final class PublicDomain
{
    /** Route names an outsider may open: the page where an HR letter's verification code is checked. */
    private const ROUTE_PREFIXES = ['letter-check.'];

    /**
     * The public origin without a trailing slash, or null when none is set or it is the staff address itself.
     *
     * @throws ValidationException when the setting is not a bare HTTPS origin.
     */
    public static function origin(): ?string
    {
        $origin = rtrim(trim((string) config('services.public_site.url')), '/');
        if ($origin === '') {
            return null;
        }

        $parts = parse_url($origin);
        if (! filter_var($origin, FILTER_VALIDATE_URL) || ! is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || ! empty($parts['path'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            throw ValidationException::withMessages(['presentation' => 'The public address must be an HTTPS origin without a path, query or credentials. Ask your administrator to check HR_PUBLIC_URL.']);
        }

        return strtolower((string) $parts['host']) === self::staffHost() ? null : 'https://'.strtolower((string) $parts['host']);
    }

    /** The public host, or null when none is set (unset or malformed setting). */
    public static function host(): ?string
    {
        try {
            $origin = self::origin();
        } catch (ValidationException) {
            return null;
        }

        return $origin === null ? null : (string) parse_url($origin, PHP_URL_HOST);
    }

    /** A public page's address: on the public domain when one is set, else on the staff address. */
    public static function url(string $routeName, mixed $parameters = []): string
    {
        $origin = self::origin();

        return $origin === null ? route($routeName, $parameters) : $origin.route($routeName, $parameters, false);
    }

    public static function isPublicRoute(?string $routeName): bool
    {
        foreach (self::ROUTE_PREFIXES as $prefix) {
            if ($routeName !== null && str_starts_with($routeName, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private static function staffHost(): string
    {
        return strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
    }
}
