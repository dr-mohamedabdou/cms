<?php

declare(strict_types=1);

namespace Cms\Auth\Totp;

/**
 * One-time recovery codes: shown once, stored as SHA-256 hashes (the list is
 * then encrypted with the app key by the caller).
 */
final class RecoveryCodes
{
    public const int COUNT = 10;
    private const string ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    private function __construct() {}

    /**
     * @return list<string> codes formatted as xxxxx-xxxxx
     */
    public static function generate(): array
    {
        $codes = [];
        for ($i = 0; $i < self::COUNT; ++$i) {
            $code = '';
            for ($j = 0; $j < 10; ++$j) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $codes[] = substr($code, 0, 5) . '-' . substr($code, 5);
        }

        return $codes;
    }

    public static function hash(#[\SensitiveParameter] string $code): string
    {
        return hash('sha256', strtolower(str_replace([' ', '-'], '', $code)));
    }

    /**
     * @param list<string> $hashes
     *
     * @return list<string>|null the remaining hashes when the code matched, or null
     */
    public static function consume(array $hashes, #[\SensitiveParameter] string $code): ?array
    {
        $given = self::hash($code);
        $remaining = [];
        $matched = false;
        foreach ($hashes as $hash) {
            if (!$matched && hash_equals($hash, $given)) {
                $matched = true;

                continue;
            }
            $remaining[] = $hash;
        }

        return $matched ? $remaining : null;
    }
}
