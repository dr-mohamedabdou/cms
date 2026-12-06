<?php

declare(strict_types=1);

namespace Cms\Contracts\Platform;

/**
 * Outbound connection to a central management platform (Release 3).
 * Release 1 uses the null client: the site never calls home.
 *
 * @experimental Pairing and command methods are added in Phase 11.
 */
interface ManagementClientInterface
{
    public function isConfigured(): bool;

    /**
     * @param array<string, mixed> $report
     */
    public function heartbeat(array $report): void;
}
