<?php

namespace App\Hr\Links;

/**
 * Signs every call between linked installs so the receiver can tell it came from the other install, was not changed
 * and is not a replay. The signature is HMAC-SHA256, keyed with the link's secret, over the time, a random request id,
 * the link key, the side being called and the raw body. The receiver recomputes it, compares in constant time, refuses
 * a time more than five minutes away from its own clock and refuses a request id it has already seen.
 */
final class LinkSigner
{
    public const HEADER_LINK = 'X-HR-Link';

    public const HEADER_SIDE = 'X-HR-Link-Side';

    public const HEADER_TIME = 'X-HR-Timestamp';

    public const HEADER_REQUEST = 'X-HR-Request';

    public const HEADER_SIGNATURE = 'X-HR-Signature';

    public const TOLERANCE_SECONDS = 300;

    public static function signature(string $secret, int $timestamp, string $requestId, string $linkKey, string $side, string $body): string
    {
        return hash_hmac('sha256', implode("\n", ['v1', $timestamp, $requestId, $linkKey, $side, $body]), $secret);
    }

    /**
     * The headers of a signed call.
     *
     * @param  string  $side  The side of the link the receiving install is on.
     * @return array<string, string>
     */
    public static function headers(string $secret, string $linkKey, string $side, string $body, int $now, ?string $requestId = null): array
    {
        $requestId ??= bin2hex(random_bytes(16));

        return [
            self::HEADER_LINK => $linkKey,
            self::HEADER_SIDE => $side,
            self::HEADER_TIME => (string) $now,
            self::HEADER_REQUEST => $requestId,
            self::HEADER_SIGNATURE => self::signature($secret, $now, $requestId, $linkKey, $side, $body),
        ];
    }

    /**
     * Whether the signature was made with one of the secrets.
     *
     * @param  list<string>  $secrets
     */
    public static function matches(array $secrets, string $signature, int $timestamp, string $requestId, string $linkKey, string $side, string $body): bool
    {
        $matched = false;

        foreach ($secrets as $secret) {
            $matched = hash_equals(self::signature($secret, $timestamp, $requestId, $linkKey, $side, $body), $signature) || $matched;
        }

        return $matched;
    }

    /** Whether a call's time is within five minutes of now. */
    public static function fresh(int $timestamp, int $now): bool
    {
        return abs($now - $timestamp) <= self::TOLERANCE_SECONDS;
    }

    /** The shared secret both installs work out from the two random halves they exchanged when pairing. */
    public static function secretFromHalves(string $subsidiaryHalf, string $headOfficeHalf): string
    {
        return hash_hmac('sha256', $subsidiaryHalf.'|'.$headOfficeHalf, 'hr-link-pairing-v1');
    }

    /** The next secret after a rotation: worked out from the old one, so it never crosses the wire itself. */
    public static function rotated(string $oldSecret, string $half): string
    {
        return hash_hmac('sha256', 'rotate|'.$half, $oldSecret);
    }
}
