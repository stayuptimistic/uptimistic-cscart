<?php

namespace Tygh\Addons\Uptimistic;

/**
 * Checks that Uptimistic signed a request with the report secret:
 *
 *   X-Uptimistic-Timestamp: unix time
 *   X-Uptimistic-Signature: sha256=HMAC-SHA256(secret, "{timestamp}.{path and query}")
 */
class Signature
{
    const MIN_SECRET_LENGTH = 32;

    /** How many seconds a signed request stays valid; the server clocks may be this far apart. */
    const TOLERANCE = 300;

    /**
     * @param string $secret
     * @param string $timestamp
     * @param string $signature
     * @param string $request_uri The path and query, as the request has them.
     * @param int    $now
     *
     * @return bool
     */
    public static function isValid($secret, $timestamp, $signature, $request_uri, $now)
    {
        if (strlen($secret) < self::MIN_SECRET_LENGTH
            || preg_match('/^\d{1,12}$/', $timestamp) !== 1
            || abs($now - (int) $timestamp) > self::TOLERANCE
        ) {
            return false;
        }

        return hash_equals('sha256=' . hash_hmac('sha256', $timestamp . '.' . $request_uri, $secret), $signature);
    }
}
