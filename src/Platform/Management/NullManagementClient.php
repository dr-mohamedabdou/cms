<?php

declare(strict_types=1);

namespace Cms\Platform\Management;

use Cms\Contracts\Platform\ManagementClientInterface;

/**
 * Release 1: not connected to any central platform. Sends nothing.
 */
final class NullManagementClient implements ManagementClientInterface
{
    public function isConfigured(): bool
    {
        return false;
    }

    public function heartbeat(array $report): void {}
}
