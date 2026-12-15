<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

/**
 * The pure rules of mobile money: phone numbers, the callback token, and the
 * amounts a provider reports. No I/O, no vendor names, no database — everything
 * here can be checked without a provider, a network or a kernel.
 */
final class MobileMoneyRules
{
    /** The path the callback arrives on. Must match module.json (routePrefix + route). */
    public const string CALLBACK_PATH = '/api/hms/momo/callback/';

    /**
     * A Ugandan mobile number, normalised to the international form without the
     * plus sign: 256 followed by nine digits.
     *
     * Accepts "0772 123 456", "+256 772 123456", "256772123456" and "772123456".
     * Returns null for anything else rather than guessing.
     */
    public static function msisdn(string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        if (preg_match('/^256(\d{9})$/', $digits, $m) === 1) {
            return '256' . $m[1];
        }

        if (preg_match('/^0(\d{9})$/', $digits, $m) === 1) {
            return '256' . $m[1];
        }

        if (preg_match('/^(\d{9})$/', $digits, $m) === 1 && $m[1][0] === '7') {
            return '256' . $m[1];
        }

        return null;
    }

    /**
     * The last four characters of a secret, for display only.
     *
     * A secret of four characters or fewer shows nothing at all — showing the
     * whole of a short secret would be showing the secret.
     */
    public static function hintOf(string $secret): string
    {
        $length = strlen($secret);

        return $length <= 4 ? '' : substr($secret, -4);
    }

    /** A fresh callback token: 48 lowercase hex characters, so it matches the route's `alphanum`. */
    public static function newCallbackToken(): string
    {
        return bin2hex(random_bytes(24));
    }

    public static function digestOf(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Does a presented callback token match the stored digest?
     *
     * The comparison is `hash_equals` on the digest, never `===` — a timing
     * difference here would let a caller learn the digest one byte at a time.
     */
    public static function callbackTokenMatches(string $presented, string $storedDigest): bool
    {
        if ($presented === '' || $storedDigest === '') {
            return false;
        }

        return hash_equals($storedDigest, self::digestOf($presented));
    }

    /** The full callback URL an administrator pastes into the provider's portal. */
    public static function callbackUrl(string $baseUrl, string $token): string
    {
        return rtrim($baseUrl, '/') . self::CALLBACK_PATH . $token;
    }

    /**
     * A whole-shilling amount from a provider's report, or null when it cannot
     * be read as one.
     *
     * Providers may quote "1000", "1000.00" or 1000. A fractional amount such as
     * "1000.50" is NOT rounded to a shilling — it returns null, so the collection
     * is left for a person to look at rather than credited for the wrong figure.
     */
    public static function wholeShillings(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw >= 0 ? $raw : null;
        }

        if (!is_string($raw) && !is_float($raw)) {
            return null;
        }

        $text = trim((string) $raw);

        if (preg_match('/^(\d+)(?:\.0+)?$/', $text, $m) !== 1) {
            return null;
        }

        return (int) $m[1];
    }
}
