<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime\Services;

use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Extension\Api\PluginAudit;
use Cms\Extension\Plugin\PluginManifest;
use Cms\Foundation\Application;

/**
 * @internal
 */
final readonly class PluginAuditService implements PluginAudit
{
    public function __construct(private string $slug, private Application $app) {}

    public function record(string $action, ?string $subjectType = null, ?string $subjectId = null, array $context = []): void
    {
        if (preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z0-9_]+)*$/D', $action) !== 1 || strlen($action) > 48) {
            throw new \InvalidArgumentException(sprintf('Invalid audit action "%s".', $action));
        }
        $this->app->make(AuditLoggerInterface::class)->record(PluginManifest::underscored($this->slug) . '.' . $action, $subjectType, $subjectId, $context + ['plugin' => $this->slug]);
    }
}
