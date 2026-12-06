<?php

declare(strict_types=1);

namespace Cms\Contracts\Auth;

/**
 * Registers permissions at run time, for things administrators create (such
 * as a content type). Static permissions belong in a
 * PermissionProviderInterface and reach the database through `rbac:sync`.
 */
interface PermissionRegistrarInterface
{
    /**
     * Stores permissions that do not exist yet and grants each new one to its
     * default roles. Existing permissions and grants are left as they are.
     *
     * @param list<PermissionDefinition> $definitions
     *
     * @return list<string> the keys that were created
     */
    public function register(array $definitions, string $source): array;

    /**
     * Removes permissions of the given source, with their grants.
     *
     * @param list<string> $keys
     */
    public function unregister(array $keys, string $source): void;
}
