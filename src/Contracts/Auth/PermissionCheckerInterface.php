<?php

declare(strict_types=1);

namespace Cms\Contracts\Auth;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Decides whether the actor behind a request holds a permission.
 *
 * Permission keys are dotted strings ("content.post.publish"). Two keys are special:
 *  - "public":        anyone, including anonymous visitors.
 *  - "authenticated": any signed-in user.
 *
 * Phase 2 ships a checker that only allows "public"; Phase 4 (RBAC) replaces it.
 */
interface PermissionCheckerInterface
{
    public const string PUBLIC = 'public';
    public const string AUTHENTICATED = 'authenticated';

    /** Whether the request's actor holds the permission (or it is PUBLIC or AUTHENTICATED and satisfied). */
    public function isAllowed(ServerRequestInterface $request, string $permission): bool;

    /** Whether the request carries an authenticated actor (decides 401 vs 403). */
    public function isAuthenticated(ServerRequestInterface $request): bool;
}
