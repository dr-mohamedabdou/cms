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
use Cms\Settings\SettingsChanged;
use Cms\View\TwigExtensionProviderInterface;

/**
 * The extension engine (Phase 10, ADR-029). The active plugins themselves
 * are bridged in by the PluginServiceProvider that PluginLoader creates.
 */
final class ExtensionServiceProvider implements
    ServiceProviderInterface,
    PermissionProviderInterface,
    EventListenerProviderInterface,
    TwigExtensionProviderInterface,
    CommandProviderInterface
{
    public function definitions(): array
    {
        return [];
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
        ];
    }
}
