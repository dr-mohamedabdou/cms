<?php

declare(strict_types=1);

namespace Cms\Contracts\Auth;

/**
 * Implemented by service providers that define permissions.
 */
interface PermissionProviderInterface
{
    /**
     * The permissions this provider declares.
     *
     * @return list<PermissionDefinition>
     */
    public function permissions(): array;
}
