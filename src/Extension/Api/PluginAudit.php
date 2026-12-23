<?php

declare(strict_types=1);

namespace Cms\Extension\Api;

/**
 * Records the plugin's actions in the audit log.
 *
 * @api
 */
interface PluginAudit
{
    /**
     * Records an action named "{slug_with_underscores}.{action}" for the current actor.
     *
     * @param array<string, mixed> $context no secrets
     */
    public function record(string $action, ?string $subjectType = null, ?string $subjectId = null, array $context = []): void;
}
