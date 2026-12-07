<?php

declare(strict_types=1);

namespace Cms\Routing;

/**
 * Another subject's canonical path is the one requested.
 *
 * @internal
 */
final class PathTakenException extends \RuntimeException
{
    public function __construct(public readonly string $subjectType, public readonly int $subjectId)
    {
        parent::__construct('The path is taken.');
    }
}
