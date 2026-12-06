<?php

declare(strict_types=1);

namespace Cms\Auth\Totp;

/**
 * RFC 6238 TOTP: HMAC-SHA1, 30-second steps, 6 digits (ADR-023).
 */
final class Totp
{
    public const int PERIOD = 30;
    public const int DIGITS = 6;
    public const int WINDOW = 1;

    private function __construct() {}

    public static function generateSecret(): string
    {
        return random_bytes(20);
    }

    public static function step(int $timestamp): int
    {
        return intdiv($timestamp, self::PERIOD);
    }

    /**
     * @param int<1, 10> $digits
     */
    public static function code(#[\SensitiveParameter] string $secret, int $step, int $digits = self::DIGITS, string $algorithm = 'sha1'): string
    {
        $hash = hash_hmac($algorithm, pack('J', $step), $secret, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($binary % 10 ** $digits), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * Returns the matching step within ±WINDOW, or null. A step at or before
     * $lastUsedStep is refused, so a code cannot be replayed.
     */
    public static function verify(#[\SensitiveParameter] string $secret, string $code, int $timestamp, ?int $lastUsedStep): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (preg_match('/^\d{' . self::DIGITS . '}$/D', $code) !== 1) {
            return null;
        }
        $current = self::step($timestamp);
        $found = null;
        for ($step = $current - self::WINDOW; $step <= $current + self::WINDOW; ++$step) {
            // Compare every candidate, so timing does not reveal which step matched.
            if (hash_equals(self::code($secret, $step), $code) && ($lastUsedStep === null || $step > $lastUsedStep)) {
                $found ??= $step;
            }
        }

        return $found;
    }

    public static function uri(string $secret, string $issuer, string $account): string
    {
        return sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&algorithm=SHA1&digits=%d&period=%d',
            rawurlencode($issuer),
            rawurlencode($account),
            Base32::encode($secret),
            rawurlencode($issuer),
            self::DIGITS,
            self::PERIOD,
        );
    }
}
