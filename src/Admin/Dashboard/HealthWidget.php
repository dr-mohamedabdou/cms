<?php

declare(strict_types=1);

namespace Cms\Admin\Dashboard;

use Cms\Auth\Rbac\CorePermissions;
use Cms\Contracts\Admin\DashboardWidgetInterface;
use Cms\Contracts\Site\SiteContext;
use Cms\Foundation\Application;
use Cms\Foundation\Config\Config;
use Cms\Foundation\Environment;
use Cms\Foundation\Paths;
use Cms\Health\HealthService;
use Cms\Health\HealthStatus;
use Cms\Scheduler\SchedulerLock;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Configuration problems an administrator should fix. Each check is a
 * translation key; an empty list means nothing was found.
 */
final readonly class HealthWidget implements DashboardWidgetInterface
{
    public function __construct(
        private Application $app,
        private Config $config,
        private Paths $paths,
        private SiteContext $site,
        private SchedulerLock $scheduler,
        private HealthService $health,
        private ClockInterface $clock,
    ) {}

    public function id(): string
    {
        return 'core.health';
    }

    public function titleKey(): string
    {
        return 'dashboard.health.title';
    }

    public function permission(): string
    {
        return CorePermissions::SETTINGS_MANAGE;
    }

    public function order(): int
    {
        return 30;
    }

    public function template(): string
    {
        return 'admin/widgets/health.html.twig';
    }

    public function data(ServerRequestInterface $request): array
    {
        $production = $this->app->environment() === Environment::Production;
        $problems = [];
        if ($production && $this->app->isDebug()) {
            $problems[] = ['level' => 'danger', 'key' => 'dashboard.health.debug'];
        }
        if (!str_starts_with($this->site->baseUrl, 'https://')) {
            $problems[] = ['level' => $production ? 'danger' : 'warning', 'key' => 'dashboard.health.https'];
        }
        $dsn = $this->config->string('mail.dsn', 'native://default');
        if ($production && (str_starts_with($dsn, 'null:') || str_starts_with($dsn, 'log:'))) {
            $problems[] = ['level' => 'warning', 'key' => 'dashboard.health.mail'];
        }
        $configFile = $this->paths->config('app.php');
        if (is_file($configFile) && DIRECTORY_SEPARATOR === '/' && ((fileperms($configFile) ?: 0) & 0o004) !== 0) {
            $problems[] = ['level' => 'warning', 'key' => 'dashboard.health.config_permissions'];
        }
        $beat = $this->scheduler->heartbeat();
        if ($beat === null || $beat['at']->getTimestamp() < $this->clock->now()->getTimestamp() - 900) {
            $problems[] = ['level' => 'warning', 'key' => 'dashboard.health.cron'];
        }
        if ($this->health->snapshot()?->status() === HealthStatus::Fail) {
            $problems[] = ['level' => 'danger', 'key' => 'dashboard.health.failing'];
        }
        if (!$production) {
            $problems[] = ['level' => 'info', 'key' => 'dashboard.health.environment', 'parameters' => ['environment' => $this->app->environment()->value]];
        }

        return ['problems' => $problems];
    }
}
