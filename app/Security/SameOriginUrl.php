<?php

namespace App\Security;

/**
 * Decides whether a URL stays on this application.
 *
 * Absolute addresses must match the configured application URL. Outside production the current
 * request host is also accepted, so local and test requests keep working. A forged Host header
 * cannot widen that list once the app is in production.
 */
final class SameOriginUrl
{
    public static function allows(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1) {
            return false;
        }

        if (self::isRelativePath($url)) {
            return true;
        }

        $target = parse_url($url);

        if (! is_array($target) || isset($target['user']) || isset($target['pass'])) {
            return false;
        }

        $scheme = strtolower((string) ($target['scheme'] ?? ''));
        $host = strtolower((string) ($target['host'] ?? ''));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return false;
        }

        foreach (self::allowedOrigins() as $origin) {
            if ($host === $origin['host'] && self::portsMatch($scheme, $target['port'] ?? null, $origin)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{host: string, port: int|null, scheme: string}>
     */
    private static function allowedOrigins(): array
    {
        $origins = array_filter([self::origin((string) config('app.url'))]);

        if (! app()->isProduction()) {
            $request = request();

            if ($request->getHost() !== '') {
                $origins[] = [
                    'host' => strtolower($request->getHost()),
                    'port' => $request->getPort(),
                    'scheme' => $request->getScheme(),
                ];
            }
        }

        return array_values($origins);
    }

    /**
     * @return array{host: string, port: int|null, scheme: string}|null
     */
    private static function origin(string $url): ?array
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['host'])) {
            return null;
        }

        return [
            'host' => strtolower((string) $parts['host']),
            'port' => isset($parts['port']) ? (int) $parts['port'] : null,
            'scheme' => strtolower((string) ($parts['scheme'] ?? 'http')),
        ];
    }

    /**
     * @param  array{host: string, port: int|null, scheme: string}  $origin
     */
    private static function portsMatch(string $scheme, ?int $port, array $origin): bool
    {
        $targetPort = $port ?? ($scheme === 'https' ? 443 : 80);
        $originPort = $origin['port'] ?? ($origin['scheme'] === 'https' ? 443 : 80);

        return $targetPort === $originPort;
    }

    private static function isRelativePath(string $url): bool
    {
        return preg_match('#\A/(?!/)[^\s\\\\\x00-\x1F]*\z#u', $url) === 1
            && ! str_contains(strtolower($url), '://')
            && ! str_contains(strtolower($url), '%00')
            && ! str_contains(strtolower($url), '%0d')
            && ! str_contains(strtolower($url), '%0a');
    }
}
