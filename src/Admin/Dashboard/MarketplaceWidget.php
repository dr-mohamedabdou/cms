<?php

declare(strict_types=1);

namespace Cms\Admin\Dashboard;

use Cms\Contracts\Admin\DashboardWidgetInterface;
use Cms\Extension\ExtensionPermissions;
use Cms\Extension\Marketplace\ExtensionUpdates;
use Cms\Extension\Marketplace\InstalledStatus;
use Cms\Extension\Marketplace\RegistryConfig;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Extension updates and withdrawn versions from the configured registries
 * (ADR-044). Shown only when a registry is configured.
 */
final readonly class MarketplaceWidget implements DashboardWidgetInterface
{
    public function __construct(private ExtensionUpdates $updates, private RegistryConfig $config) {}

    public function id(): string
    {
        return 'core.marketplace';
    }

    public function titleKey(): string
    {
        return 'marketplace.widget.title';
    }

    public function permission(): string
    {
        return ExtensionPermissions::MANAGE;
    }

    public function order(): int
    {
        return 26;
    }

    public function template(): string
    {
        return 'admin/widgets/marketplace.html.twig';
    }

    public function data(ServerRequestInterface $request): array
    {
        $row = static fn(InstalledStatus $status): array => [
            'type' => $status->type,
            'slug' => $status->slug,
            'version' => $status->version,
            'update' => $status->update?->version,
            'level' => $status->level(),
            'revoked' => $status->revokedKey !== null,
            'security' => $status->yank()?->isSecurity() ?? false,
        ];

        return [
            'configured' => $this->config->sources() !== [],
            'notices' => array_map($row, $this->updates->notices()),
            'updates' => array_map($row, $this->updates->available()),
        ];
    }
}
