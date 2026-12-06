<?php

declare(strict_types=1);

namespace Cms\Http\Authorization;

use Cms\Contracts\Auth\PermissionCheckerInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Phase 2 placeholder until authentication and RBAC exist (Phase 4):
 * only "public" routes are reachable; everything else is denied.
 */
final class PublicOnlyPermissionChecker implements PermissionCheckerInterface
{
    public function isAllowed(ServerRequestInterface $request, string $permission): bool
    {
        return $permission === self::PUBLIC;
    }

    public function isAuthenticated(ServerRequestInterface $request): bool
    {
        return false;
    }
}
