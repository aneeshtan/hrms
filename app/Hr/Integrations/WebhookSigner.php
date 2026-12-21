<?php

namespace App\Hr\Integrations;

/**
 * Signs each webhook delivery so the receiver can tell it came from here and was not changed or replayed. The header
 * is `X-HR-Signature: t=<unix time>,v1=<hex>`, where the hex is HMAC-SHA256 of "<unix time>.<raw body>" keyed with the
 * endpoint's secret. A receiver recomputes it, compares in constant time and refuses a time more than five minutes old.
 */
final class WebhookSigner
{
    public const HEADER = 'X-HR-Signature';

    public const TOLERANCE_SECONDS = 300;

    public static function signature(string $secret, int $timestamp, string $body): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    public static function header(string $secret, int $timestamp, string $body): string
    {
        return 't='.$timestamp.',v1='.self::signature($secret, $timestamp, $body);
    }

    /** The receiver's check, used by tests and the "send test event" page to show it works end to end. */
    public static function verify(string $secret, string $header, string $body, int $now): bool
    {
        if (preg_match('/^t=(\d{1,12}),v1=([0-9a-f]{64})$/', $header, $matches) !== 1) {
            return false;
        }

        $timestamp = (int) $matches[1];

        return abs($now - $timestamp) <= self::TOLERANCE_SECONDS
            && hash_equals(self::signature($secret, $timestamp, $body), $matches[2]);
    }
}
