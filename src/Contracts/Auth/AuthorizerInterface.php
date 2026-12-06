<?php

declare(strict_types=1);

namespace Cms\Contracts\Auth;

/**
 * Authorizes the current actor for a permission. Every mutating service method
 * calls authorize() before changing state (CLAUDE.md rule 6).
 *
 * Phase 3 knows the system actor (installer, console) and the anonymous actor.
 * Phase 4 adds user actors and RBAC behind this interface (ADR-022).
 */
interface AuthorizerInterface
{
    /**
     * @throws AuthorizationException when the current actor lacks the permission
     */
    public function authorize(string $permission): void;

    public function isAllowed(string $permission): bool;
}
