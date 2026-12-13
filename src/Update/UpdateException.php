<?php

declare(strict_types=1);

namespace Cms\Update;

/**
 * A refused or failed update, with a translation key ("updates.error.*").
 *
 * @internal
 */
final class UpdateException extends \RuntimeException
{
    /**
     * @param array<string, string|int> $parameters
     */
    public function __construct(public readonly string $key, string $message, public readonly array $parameters = [], ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
