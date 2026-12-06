<?php

declare(strict_types=1);

namespace Cms\Auth\Password;

use Cms\Foundation\Paths;

/**
 * NIST SP 800-63B style: a minimum length, no composition rules, and a check
 * against a list of common passwords (ADR-023).
 */
final class PasswordPolicy
{
    public const int MIN_LENGTH = 12;
    public const int MAX_BYTES = 1024;

    /** @var array<string, true>|null */
    private ?array $common = null;

    public function __construct(private readonly Paths $paths) {}

    /**
     * @param list<string> $context values the password must not equal or contain (email, name)
     *
     * @return string|null a translation key describing the problem, or null when acceptable
     */
    public function problem(#[\SensitiveParameter] string $password, array $context = []): ?string
    {
        if (mb_strlen($password) < self::MIN_LENGTH) {
            return 'password.too_short';
        }
        if (strlen($password) > self::MAX_BYTES) {
            return 'password.too_long';
        }
        $lower = mb_strtolower($password);
        if (isset($this->common()[$lower]) || count(array_unique(mb_str_split($lower))) < 4) {
            return 'password.too_common';
        }
        foreach ($context as $value) {
            $value = mb_strtolower(trim($value));
            $local = explode('@', $value)[0];
            foreach ([$value, $local] as $part) {
                if (mb_strlen($part) >= 4 && str_contains($lower, $part)) {
                    return 'password.contains_personal';
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, true>
     */
    private function common(): array
    {
        if ($this->common === null) {
            $lines = @file($this->paths->resources('security/common-passwords.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($lines === false) {
                throw new \RuntimeException('The common-password list is missing (resources/security/common-passwords.txt).');
            }
            $this->common = array_fill_keys($lines, true);
        }

        return $this->common;
    }
}
