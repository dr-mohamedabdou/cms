<?php

declare(strict_types=1);

namespace Cms\Bootstrap;

use Cms\Extension\Runtime\PluginLoader;
use Cms\Foundation\Application;
use Cms\Foundation\Paths;

/**
 * Assembles the application from the core modules. This is the only class allowed
 * to know every core module (it sits in the top "Bootstrap" architecture layer).
 */
final class AppFactory
{
    /** Core providers, in registration order. */
    public const array CORE_PROVIDERS = [
        \Cms\Foundation\FoundationServiceProvider::class,
        \Cms\Logging\LoggingServiceProvider::class,
        \Cms\Events\EventsServiceProvider::class,
        \Cms\Database\DatabaseServiceProvider::class,
        \Cms\Security\SecurityServiceProvider::class,
        \Cms\Settings\SettingsServiceProvider::class,
        \Cms\Platform\PlatformServiceProvider::class,
        \Cms\Http\HttpServiceProvider::class,
        \Cms\Site\SiteServiceProvider::class,
        \Cms\View\ViewServiceProvider::class,
        \Cms\Maintenance\MaintenanceServiceProvider::class,
        \Cms\Session\SessionServiceProvider::class,
        \Cms\Mail\MailServiceProvider::class,
        \Cms\Audit\AuditServiceProvider::class,
        \Cms\Scheduler\SchedulerServiceProvider::class,
        \Cms\Health\HealthServiceProvider::class,
        \Cms\Backup\BackupServiceProvider::class,
        \Cms\Update\UpdateServiceProvider::class,
        \Cms\Management\ManagementServiceProvider::class,
        \Cms\Notification\NotificationServiceProvider::class,
        \Cms\Auth\AuthServiceProvider::class,
        \Cms\Content\ContentServiceProvider::class,
        \Cms\Media\MediaServiceProvider::class,
        \Cms\Routing\RoutingServiceProvider::class,
        \Cms\Theme\ThemeServiceProvider::class,
        \Cms\Menus\MenusServiceProvider::class,
        \Cms\Seo\SeoServiceProvider::class,
        \Cms\Search\SearchServiceProvider::class,
        \Cms\Report\ReportServiceProvider::class,
        \Cms\Sdk\SdkServiceProvider::class,
        \Cms\Extension\ExtensionServiceProvider::class,
        \Cms\Api\ApiServiceProvider::class,
        \Cms\StarterPack\StarterPackServiceProvider::class,
        \Cms\Admin\AdminServiceProvider::class,
        \Cms\Admin\ContentAdminServiceProvider::class,
        \Cms\Admin\MediaAdminServiceProvider::class,
        \Cms\Admin\FrontendAdminServiceProvider::class,
        \Cms\Admin\SeoAdminServiceProvider::class,
        \Cms\Admin\ExtensionAdminServiceProvider::class,
        \Cms\Admin\ApiAdminServiceProvider::class,
        \Cms\Admin\SystemAdminServiceProvider::class,
        \Cms\Admin\ReportAdminServiceProvider::class,
        \Cms\Install\InstallServiceProvider::class,
        \Cms\Console\ConsoleServiceProvider::class,
        \Cms\Frontend\FrontendServiceProvider::class,
    ];

    /**
     * @param array<string, mixed> $configOverrides
     */
    public static function create(Paths $paths, array $configOverrides = []): Application
    {
        return Application::create($paths, self::CORE_PROVIDERS, $configOverrides, PluginLoader::providers(...));
    }
}
