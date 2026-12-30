<?php

namespace App\Services;

/**
 * Time-based one-time codes (RFC 6238 over RFC 4226 HOTP) for the admins' two-factor sign-in (decisions.md 2026-12-30),
 * written with PHP's hash_hmac so no package is needed: SHA-1, 30-second steps, 6 digits, the step before and after
 * accepted (a phone clock a little off). Keys are 20 random bytes written in base32 (RFC 4648, no padding), the form
 * authenticator apps take as a typed key or in an otpauth:// link.
 */
final class Totp
{
    public const PERIOD = 30;

    public const DIGITS = 6;

    /** Steps accepted before and after the current one. */
    public const WINDOW = 1;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** A new key: 20 random bytes (160 bits, RFC 4226's recommended length), base32. */
    public static function newSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $bytes === '' ? '' : $out;
    }

    /** Decodes a base32 key (case, spaces and padding ignored); null when it holds another character. */
    public static function base32Decode(string $text): ?string
    {
        $text = strtoupper((string) preg_replace('/[\s=-]+/', '', $text));
        if ($text === '' || strspn($text, self::ALPHABET) !== strlen($text)) {
            return null;
        }
        $bits = '';
        foreach (str_split($text) as $char) {
            $bits .= str_pad(decbin(strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }

    /** The time step of a Unix time. */
    public static function step(?int $time = null): int
    {
        return intdiv($time ?? now()->getTimestamp(), self::PERIOD);
    }

    /** The code of a raw key (bytes) at a time step (RFC 4226 dynamic truncation). */
    public static function codeAt(string $key, int $step, int $digits = self::DIGITS): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $number = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

        return str_pad((string) ($number % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * The time step a typed code matches (the current step or one step either side), or null. Spaces in the code are
     * ignored ("123 456"); anything but 6 digits never matches. Every step is compared in constant time.
     */
    public static function match(string $secret, string $code, ?int $time = null): ?int
    {
        $code = (string) preg_replace('/\s+/', '', $code);
        $key = self::base32Decode($secret);
        if ($key === null || preg_match('/^\d{'.self::DIGITS.'}$/', $code) !== 1) {
            return null;
        }
        $now = self::step($time);
        $found = null;
        for ($step = $now - self::WINDOW; $step <= $now + self::WINDOW; $step++) {
            if (hash_equals(self::codeAt($key, $step), $code) && $found === null) {
                $found = $step;
            }
        }

        return $found;
    }

    /** The key in groups of four for typing ("ABCD EFGH …"). */
    public static function grouped(string $secret): string
    {
        return trim(chunk_split($secret, 4, ' '));
    }

    /** The otpauth:// link authenticator apps open (Key URI format): issuer and account name, the key and its settings. */
    public static function uri(string $secret, string $account, string $issuer): string
    {
        $label = rawurlencode($issuer).':'.rawurlencode($account);

        return 'otpauth://totp/'.$label.'?'.http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => self::DIGITS,
            'period' => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
