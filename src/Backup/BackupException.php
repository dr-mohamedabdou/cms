<?php

declare(strict_types=1);

namespace Cms\Backup;

/**
 * A backup or restore that was refused or failed. The key is a translation
 * key ("backups.error.*") with its parameters.
 *
 * @internal
 */
final class BackupException extends \RuntimeException
{
    /**
     * @param array<string, string|int> $parameters
     */
    public function __construct(public readonly string $key, string $message, public readonly array $parameters = [], ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
