<?php

declare(strict_types=1);

namespace Cms\Security;

use Cms\Contracts\Auth\ActorType;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Auth\AuthorizerInterface;

/**
 * Phase 3 authorizer: the system actor may do everything, every other actor
 * nothing. Replaced by role-based authorization in Phase 4 (ADR-022).
 */
final readonly class ActorAuthorizer implements AuthorizerInterface
{
    public function __construct(private ActorContext $context) {}

    public function authorize(string $permission): void
    {
        if (!$this->isAllowed($permission)) {
            throw new AuthorizationException($permission);
        }
    }

    public function isAllowed(string $permission): bool
    {
        return $this->context->actor()->type === ActorType::System;
    }
}
