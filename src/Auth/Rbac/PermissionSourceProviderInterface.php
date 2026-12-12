<?php

declare(strict_types=1);

namespace Cms\Auth\Rbac;

/**
 * A permission provider whose permissions belong to something other than
 * the core, such as a plugin ("plugin:{slug}"). The source is recorded in
 * the permissions table so the owner can remove its permissions later.
 *
 * @internal
 */
interface PermissionSourceProviderInterface
{
    /** The source of one of the provider's permissions. */
    public function permissionSource(string $key): string;
}
