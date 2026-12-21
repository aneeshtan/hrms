<?php

namespace App\Auth;

/**
 * Decides whether the current request comes from an office address the administrator listed.
 *
 * The address never signs anyone in and never skips the authenticator by itself. It only lets a browser
 * that already passed the authenticator keep that trust while people are in the office.
 */
final class OfficeNetwork
{
    public function contains(?string $ip): bool
    {
        return $this->matchesAny($ip, $this->entries());
    }

    /**
     * Whether the address is one of these IPs or falls in one of these CIDR ranges. Malformed entries never match.
     *
     * @param  list<string>  $entries
     */
    public function matchesAny(?string $ip, array $entries): bool
    {
        if (! is_string($ip) || $ip === '') {
            return false;
        }

        foreach ($entries as $entry) {
            if (is_string($entry) && $entry !== '' && $entry !== '*' && $this->matches($ip, $entry)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The IPs and ranges listed on the server in HR_OFFICE_IPS.
     *
     * @return list<string>
     */
    public function configuredEntries(): array
    {
        return $this->entries();
    }

    /**
     * @return list<string>
     */
    private function entries(): array
    {
        $configured = config('hr.auth.office_ips', []);

        if (! is_array($configured)) {
            return [];
        }

        $entries = [];

        foreach ($configured as $entry) {
            if (is_string($entry) && $entry !== '' && $entry !== '*') {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    private function matches(string $ip, string $entry): bool
    {
        if (filter_var($entry, FILTER_VALIDATE_IP) !== false) {
            return $this->sameAddress($ip, $entry);
        }

        if (preg_match('#\A(.+)/(\d{1,3})\z#', $entry, $matches) !== 1) {
            return false;
        }

        return $this->inNetwork($ip, $matches[1], (int) $matches[2]);
    }

    private function sameAddress(string $left, string $right): bool
    {
        $leftPacked = inet_pton($left);
        $rightPacked = inet_pton($right);

        return is_string($leftPacked)
            && is_string($rightPacked)
            && strlen($leftPacked) === strlen($rightPacked)
            && hash_equals($leftPacked, $rightPacked);
    }

    private function inNetwork(string $ip, string $network, int $bits): bool
    {
        $ipPacked = inet_pton($ip);
        $networkPacked = inet_pton($network);

        if (! is_string($ipPacked) || ! is_string($networkPacked) || strlen($ipPacked) !== strlen($networkPacked)) {
            return false;
        }

        $maxBits = strlen($ipPacked) * 8;

        if ($bits < 1 || $bits > $maxBits) {
            return false;
        }

        $wholeBytes = intdiv($bits, 8);
        $remainder = $bits % 8;

        if ($wholeBytes > 0 && ! hash_equals(substr($ipPacked, 0, $wholeBytes), substr($networkPacked, 0, $wholeBytes))) {
            return false;
        }

        if ($remainder === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($ipPacked[$wholeBytes]) & $mask) === (ord($networkPacked[$wholeBytes]) & $mask);
    }
}
