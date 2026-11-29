<?php

declare(strict_types=1);

namespace BardiyaMap\Sdk;

/**
 * Verifies `X-Bardiya-Webhook-Signature` over the exact bytes received.
 *
 * The scheme is shared with the TypeScript, Go, Java and .NET SDKs and matches
 * the delivery worker: `v1=hex(HMAC-SHA256(secret, "<timestamp>." + body))`.
 *
 * A re-serialised payload will not verify: JSON key order and spacing change the
 * bytes. Always pass the raw request body.
 */
final class WebhookSignature
{
    /** Maximum accepted age of `X-Bardiya-Webhook-Timestamp`, in seconds. */
    public const MAX_TIMESTAMP_AGE_SECONDS = 300;

    /** Maximum allowed future clock skew, in seconds. */
    public const MAX_FUTURE_CLOCK_SKEW_SECONDS = 60;

    public static function verify(
        string $secret,
        int $timestamp,
        string $body,
        string $signature,
        ?int $now = null
    ): bool {
        if ($secret === '' || $signature === '') {
            return false;
        }

        $nowSeconds = $now ?? time();
        if (($timestamp > $nowSeconds && ($timestamp - $nowSeconds) > self::MAX_FUTURE_CLOCK_SKEW_SECONDS)
            || ($nowSeconds >= $timestamp && ($nowSeconds - $timestamp) > self::MAX_TIMESTAMP_AGE_SECONDS)
        ) {
            return false;
        }

        if (!str_starts_with($signature, 'v1=')) {
            return false;
        }
        $provided = substr($signature, 3);
        if (strlen($provided) !== 64 || !ctype_xdigit($provided)) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $body, $secret);

        return hash_equals($expected, strtolower($provided));
    }
}
