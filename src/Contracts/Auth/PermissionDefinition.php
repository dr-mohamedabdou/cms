<?php

declare(strict_types=1);

namespace Cms\Contracts\Auth;

/**
 * A permission that the core or an extension defines. Stored in the
 * permissions table by `rbac:sync`; new permissions are granted to
 * $defaultRoles once, after which administrators manage grants.
 */
final readonly class PermissionDefinition
{
    private const string PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/D';

    /**
     * @param array<string, string> $description locale => text
     * @param list<string> $defaultRoles role slugs granted this permission when it is first created
     */
    public function __construct(
        public string $key,
        public array $description,
        public bool $dangerous = false,
        public array $defaultRoles = [],
    ) {
        if (preg_match(self::PATTERN, $key) !== 1 || strlen($key) > 191) {
            throw new \InvalidArgumentException(sprintf('Invalid permission key "%s".', $key));
        }
    }
}
