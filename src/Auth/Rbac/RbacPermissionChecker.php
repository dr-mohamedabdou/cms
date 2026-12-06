<?php

declare(strict_types=1);

namespace Cms\Auth\Rbac;

use Cms\Auth\User\User;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Auth\PermissionCheckerInterface;
use Cms\Http\RequestAttribute;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Route-level checks. AuthenticationMiddleware has already set the actor for
 * this request, so permission keys are delegated to the authorizer.
 */
final readonly class RbacPermissionChecker implements PermissionCheckerInterface
{
    public function __construct(private AuthorizerInterface $authorizer) {}

    public function isAllowed(ServerRequestInterface $request, string $permission): bool
    {
        return match ($permission) {
            self::PUBLIC => true,
            self::AUTHENTICATED => $this->isAuthenticated($request),
            default => $this->isAuthenticated($request) && $this->authorizer->isAllowed($permission),
        };
    }

    public function isAuthenticated(ServerRequestInterface $request): bool
    {
        return $request->getAttribute(RequestAttribute::USER) instanceof User;
    }
}
