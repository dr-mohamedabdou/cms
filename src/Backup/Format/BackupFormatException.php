<?php

declare(strict_types=1);

namespace Cms\Backup\Format;

/**
 * A backup file that cannot be read: truncated, altered, of an unknown
 * format, or encrypted with another passphrase. The code is a translation
 * key ("backups.error.*").
 *
 * @internal
 */
final class BackupFormatException extends \RuntimeException
{
    public function __construct(public readonly string $key, string $message)
    {
        parent::__construct($message);
    }
}
