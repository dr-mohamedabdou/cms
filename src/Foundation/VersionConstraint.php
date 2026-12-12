<?php

declare(strict_types=1);

namespace Cms\Foundation;

/**
 * Version constraints for themes, plugins and packs: "*", "1.2", "^1.2",
 * "~1.2", ">=1.2", ">1.2", "<=1.2", "<2.0", several separated by spaces
 * (all must hold) and alternatives separated by "||". "^" keeps the major
 * version (or the minor below 1.0) and "~" the minor. Pre-release labels on
 * the version are ignored.
 */
final class VersionConstraint
{
    private const string PART = '/^(\^|~|>=|<=|>|<|=)?(\d+(?:\.\d+){0,2})(?:-[0-9A-Za-z.]+)?$/D';

    private function __construct() {}

    public static function isValid(string $constraint): bool
    {
        if (strlen($constraint) > 64) {
            return false;
        }
        foreach (self::alternatives($constraint) as $parts) {
            if ($parts === []) {
                return false;
            }
            foreach ($parts as $part) {
                if ($part !== '*' && preg_match(self::PART, $part) !== 1) {
                    return false;
                }
            }
        }

        return true;
    }

    public static function satisfies(string $constraint, string $version): bool
    {
        if (!self::isValid($constraint)) {
            return false;
        }
        foreach (self::alternatives($constraint) as $parts) {
            $all = true;
            foreach ($parts as $part) {
                if (!self::part($part, $version)) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<list<string>>
     */
    private static function alternatives(string $constraint): array
    {
        $result = [];
        foreach (explode('||', $constraint) as $alternative) {
            $parts = preg_split('/\s+/', trim($alternative), -1, PREG_SPLIT_NO_EMPTY);
            $result[] = $parts === false ? [] : $parts;
        }

        return $result;
    }

    private static function part(string $part, string $version): bool
    {
        if ($part === '*') {
            return true;
        }
        preg_match(self::PART, $part, $m);
        $operator = $m[1] ?? '';
        $want = array_map(intval(...), array_pad(explode('.', $m[2] ?? '0'), 3, '0'));
        $have = array_map(intval(...), array_pad(explode('.', explode('-', $version)[0]), 3, '0'));
        $comparison = version_compare(implode('.', $have), implode('.', $want));

        return match ($operator) {
            '>=' => $comparison >= 0,
            '>' => $comparison > 0,
            '<=' => $comparison <= 0,
            '<' => $comparison < 0,
            '~' => $comparison >= 0 && $have[0] === $want[0] && $have[1] === $want[1],
            '^' => $comparison >= 0 && $have[0] === $want[0] && ($want[0] > 0 || $have[1] === $want[1]),
            default => $comparison === 0,
        };
    }
}
