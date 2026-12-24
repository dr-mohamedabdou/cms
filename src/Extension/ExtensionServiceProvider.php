<?php

declare(strict_types=1);

namespace Cms\Extension;

use Cms\Console\CommandProviderInterface;
use Cms\Contracts\Auth\PermissionProviderInterface;
use Cms\Contracts\Event\DomainEvent;
use Cms\Events\EventListenerProviderInterface;
use Cms\Extension\Runtime\PluginTwigExtension;
use Cms\Extension\Runtime\PublicEventBridge;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Health\HealthCheckProviderInterface;
use Cms\Scheduler\Frequency;
use Cms\Scheduler\ScheduledTask;
use Cms\Scheduler\TaskProviderInterface;
use Cms\Settings\SettingsChanged;
use Cms\View\TwigExtensionProviderInterface;

use function DI\autowire;

/**
 * The extension engine (Phase 10, ADR-029). The active plugins themselves
 * are bridged in by the PluginServiceProvider that PluginLoader creates.
 */
final class ExtensionServiceProvider implements
    ServiceProviderInterface,
    PermissionProviderInterface,
    EventListenerProviderInterface,
    TwigExtensionProviderInterface,
    CommandProviderInterface,
    TaskProviderInterface,
    HealthCheckProviderInterface
{
    public function definitions(): array
    {
        return [Marketplace\RegistryTransport::class => autowire(Marketplace\HttpRegistryTransport::class)];
    }

    public function permissions(): array
    {
        return ExtensionPermissions::definitions();
    }

    public function listeners(): array
    {
        return [
            DomainEvent::class => [[PublicEventBridge::class, 'domain']],
            SettingsChanged::class => [[PublicEventBridge::class, 'settings']],
        ];
    }

    /** Admin and theme environments both get the plugins' Twig functions. */
    public function twigExtensions(): array
    {
        return [PluginTwigExtension::class];
    }

    public function commands(): array
    {
        return [
            Command\ExtensionListCommand::class,
            Command\ExtensionSyncCommand::class,
            Command\PluginInstallCommand::class,
            Command\PluginActivateCommand::class,
            Command\PluginDeactivateCommand::class,
            Command\PluginUpgradeCommand::class,
            Command\PluginUninstallCommand::class,
            Command\SafeModeCommand::class,
            Command\IntegrityCheckCommand::class,
            Command\IntegrityGenerateCommand::class,
            Command\ExtensionsRefreshCommand::class,
            Command\ExtensionsInstallCommand::class,
            Command\ExtensionsUpdateCommand::class,
        ];
    }

    public function scheduledTasks(): array
    {
        return [
            // Mondays at 03:30 UTC (the first run is as soon as the scheduler runs).
            new ScheduledTask('extensions.integrity', Frequency::Weekly, [Integrity\IntegrityTask::class, '__invoke'], 210, 'Checks core and extension files against their recorded hashes.'),
            // Daily at 04:10 UTC; does nothing until a registry is configured (ADR-044).
            new ScheduledTask('extensions.registries', Frequency::Daily, [Marketplace\RegistryRefreshTask::class, '__invoke'], 250, 'Fetches the configured extension registries for updates and withdrawn versions.'),
        ];
    }

    public function healthChecks(): array
    {
        return [Integrity\IntegrityHealthCheck::class, Marketplace\MarketplaceHealthCheck::class];
    }
}
