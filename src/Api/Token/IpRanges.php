<?php

declare(strict_types=1);

namespace Cms\Api\Token;

/**
 * IP addresses and CIDR ranges (IPv4 and IPv6) of a token's allow-list.
 */
final class IpRanges
{
    private function __construct() {}

    public static function isValid(string $entry): bool
    {
        [$address, $bits] = self::split($entry);
        $packed = $address === null ? false : @inet_pton($address);
        if ($packed === false || filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return $bits === null || ($bits >= 0 && $bits <= strlen($packed) * 8);
    }

    /**
     * @param list<string> $ranges
     */
    public static function contains(array $ranges, ?string $ip): bool
    {
        if ($ranges === []) {
            return true;
        }
        $packedIp = $ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false ? false : @inet_pton($ip);
        if ($packedIp === false) {
            return false;
        }
        foreach ($ranges as $range) {
            if (self::matches($range, $packedIp)) {
                return true;
            }
        }

        return false;
    }

    private static function matches(string $range, string $packedIp): bool
    {
        if (!self::isValid($range)) {
            return false;
        }
        [$address, $bits] = self::split($range);
        $packedRange = @inet_pton((string) $address);
        if ($packedRange === false || strlen($packedRange) !== strlen($packedIp)) {
            return false;
        }
        $bits ??= strlen($packedRange) * 8;
        $bytes = intdiv($bits, 8);
        if (substr($packedIp, 0, $bytes) !== substr($packedRange, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packedIp[$bytes]) & $mask) === (ord($packedRange[$bytes]) & $mask);
    }

    /**
     * @return array{0: ?string, 1: ?int}
     */
    private static function split(string $entry): array
    {
        if (preg_match('/^([0-9A-Fa-f:.]{2,45})(?:\/([0-9]{1,3}))?$/D', trim($entry), $m) !== 1) {
            return [null, null];
        }

        return [$m[1], isset($m[2]) ? (int) $m[2] : null];
    }
}
