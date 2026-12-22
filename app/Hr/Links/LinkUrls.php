<?php

namespace App\Hr\Links;

use App\Hr\Integrations\HostResolver;
use App\Hr\Integrations\WebhookUrls;
use InvalidArgumentException;

/**
 * Which addresses another install may have. The same rule as webhook addresses (WebhookUrls): https only, no user
 * name or password, and a host whose every address is on the public internet, looked up again before every call and
 * connected to at the address that was checked. Only when HR_LINKS_ALLOW_LOCAL is switched on, and never in
 * production, may an install be reached over http or on a private or loopback address, so two installs can be tried
 * side by side on one machine. The environment name alone never allows it: an install left on APP_ENV=local must not
 * call into its own private network. An address is kept as its scheme, host and port: no path, query or fragment.
 */
class LinkUrls
{
    public function __construct(
        private readonly WebhookUrls $urls,
        private readonly HostResolver $resolver,
    ) {}

    /** Whether http and private addresses are allowed here: only when switched on, and never in production. */
    public static function allowsLocal(): bool
    {
        return (bool) config('hr.links.allow_local', false) && ! app()->isProduction();
    }

    /**
     * The install's base address in a standard form.
     *
     * @throws InvalidArgumentException
     */
    public static function normalise(string $url): string
    {
        $url = trim($url);
        $parts = parse_url($url);

        if ($url === '' || strlen($url) > WebhookUrls::MAX_LENGTH || ! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw new InvalidArgumentException('The other install\'s address is not a full web address.');
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('The other install\'s address may not carry a user name, password or query.');
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $port = isset($parts['port']) ? ':'.(int) $parts['port'] : '';
        $path = rtrim((string) ($parts['path'] ?? ''), '/');

        if (preg_match('#^(/[A-Za-z0-9._~\-]+)*$#', $path) !== 1) {
            throw new InvalidArgumentException('The other install\'s address has a path that cannot be used.');
        }

        return $scheme.'://'.$host.$port.$path;
    }

    /**
     * Checks an address before a call and gives where to connect. The ip is null only for a local address allowed here.
     *
     * @return array{host: string, port: int, ip: string|null}
     *
     * @throws InvalidArgumentException With the reason in plain words.
     */
    public function check(string $url): array
    {
        $url = self::normalise($url);

        if (! self::allowsLocal()) {
            return $this->urls->check($url);
        }

        $parts = (array) parse_url($url);

        if (! in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
            throw new InvalidArgumentException('The address must start with https://.');
        }

        $host = trim((string) $parts['host'], '[]');
        $port = (int) ($parts['port'] ?? (($parts['scheme'] ?? '') === 'http' ? 80 : 443));
        $addresses = $this->resolver->resolve($host);

        return ['host' => $host, 'port' => $port, 'ip' => $addresses[0] ?? null];
    }
}
