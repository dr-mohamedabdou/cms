<?php

declare(strict_types=1);

namespace Cms\Contracts\Audit;

/**
 * Appends to the tamper-evident audit log (SECURITY.md §7). The actor, IP,
 * user agent and request ID are taken from the current context.
 *
 * Call it AFTER the change is committed, never inside an open transaction.
 */
interface AuditLoggerInterface
{
    /**
     * Records an action of the current actor in the audit log.
     *
     * @param string $action dotted event name, e.g. "auth.login.failed"
     * @param array<string, mixed> $context details; secrets are redacted automatically
     */
    public function record(string $action, ?string $subjectType = null, ?string $subjectId = null, array $context = []): void;
}
