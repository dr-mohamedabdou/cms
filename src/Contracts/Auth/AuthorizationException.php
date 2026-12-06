<?php

declare(strict_types=1);

namespace Cms\Contracts\Auth;

/**
 * The current actor may not perform an action. Rendered as HTTP 403.
 */
final class AuthorizationException extends \RuntimeException
{
    public function __construct(public readonly string $permission)
    {
        parent::__construct(sprintf('Not authorized: %s.', $permission));
    }
}
