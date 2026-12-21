<?php

namespace App\Hr\Integrations;

use InvalidArgumentException;

/**
 * Which addresses HR events may be sent to. Only https, with no user name or password in the address, to a host whose
 * every address is on the public internet: never this server, the office network, a cloud metadata address or any
 * other private, loopback, link-local or reserved range, so a webhook can never be used to reach inside. The host is
 * looked up when the endpoint is saved and again before every delivery (a name can be pointed elsewhere later), and the
 * delivery connects to the address that was checked.
 */
class WebhookUrls
{
    public const MAX_LENGTH = 500;

    /** Ranges no webhook may reach, IPv4 and IPv6. */
    private const BLOCKED = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24',
        '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24',
        '224.0.0.0/4', '240.0.0.0/4', '255.255.255.255/32',
        '::/128', '::1/128', '::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64', '2001::/23', '2001:db8::/32',
        '2002::/16', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
    ];

    public function __construct(private readonly HostResolver $resolver) {}

    /**
     * Checks an address and the host it names, and gives the host, port and the checked address to connect to.
     *
     * @return array{host: string, port: int, ip: string}
     *
     * @throws InvalidArgumentException When the address may not be used, with the reason in plain words.
     */
    public function check(string $url): array
    {
        $url = trim($url);

        if ($url === '' || strlen($url) > self::MAX_LENGTH || preg_match('/[\s\x00-\x1F\x7F]/', $url) === 1) {
            throw new InvalidArgumentException('Enter a full https address of up to '.self::MAX_LENGTH.' characters.');
        }

        $parts = parse_url($url);

        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || ($parts['host'] ?? '') === '') {
            throw new InvalidArgumentException('The address must start with https:// and name a host.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('The address may not carry a user name or password.');
        }

        $port = (int) ($parts['port'] ?? 443);

        if ($port !== 443 && ($port < 1024 || $port > 65535)) {
            throw new InvalidArgumentException('Use port 443, or a port from 1024 up.');
        }

        $host = strtolower(trim((string) $parts['host'], '[]'));

        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new InvalidArgumentException('The address must be on the public internet.');
        }

        $addresses = $this->resolver->resolve($host);

        if ($addresses === []) {
            throw new InvalidArgumentException('The host '.$host.' could not be found.');
        }

        foreach ($addresses as $address) {
            if (! self::isPublic($address)) {
                throw new InvalidArgumentException('The address must be on the public internet, not a private, local or reserved one.');
            }
        }

        return ['host' => $host, 'port' => $port, 'ip' => $addresses[0]];
    }

    /** Whether an IP address is outside every blocked range. Anything that is not an IP address is refused. */
    public static function isPublic(string $ip): bool
    {
        $packed = @inet_pton($ip);

        if ($packed === false) {
            return false;
        }

        foreach (self::BLOCKED as $range) {
            [$network, $bits] = explode('/', $range);
            $base = inet_pton($network);

            if ($base !== false && strlen($base) === strlen($packed) && self::inRange($packed, $base, (int) $bits)) {
                return false;
            }
        }

        return true;
    }

    private static function inRange(string $packed, string $base, int $bits): bool
    {
        $whole = intdiv($bits, 8);

        if (strncmp($packed, $base, $whole) !== 0) {
            return false;
        }

        $rest = $bits % 8;

        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed[$whole]) & $mask) === (ord($base[$whole]) & $mask);
    }
}
