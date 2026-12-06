<?php

declare(strict_types=1);

namespace Cms\Database;

/**
 * Validation and quoting of SQL identifiers. Identifiers are never taken from
 * user input; validating them anyway prevents injection through careless code.
 */
final class Identifier
{
    private const string PATTERN = '/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D';

    private function __construct() {}

    public static function assertValid(string $name): string
    {
        if (preg_match(self::PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid SQL identifier "%s".', $name));
        }

        return $name;
    }

    public static function quote(string $name): string
    {
        return '`' . self::assertValid($name) . '`';
    }
}
