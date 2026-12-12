<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime;

/**
 * The plugin's files carry a newer version than the one installed; it is not
 * loaded until a Super Administrator runs the upgrade.
 *
 * @internal
 */
final class UpgradePendingException extends \RuntimeException
{
    public function __construct(public readonly string $installed, public readonly string $onDisk)
    {
        parent::__construct(sprintf('Version %s is on disk but %s is installed: run the upgrade.', $onDisk, $installed));
    }
}
