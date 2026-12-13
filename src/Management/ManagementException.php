<?php

declare(strict_types=1);

namespace Cms\Management;

/**
 * A refused pairing or peer action, with a translatable key.
 *
 * @internal
 */
final class ManagementException extends \RuntimeException
{
    /**
     * @param array<string, string|int> $parameters
     */
    public function __construct(public readonly string $key, string $message, public readonly array $parameters = [])
    {
        parent::__construct($message);
    }
}
