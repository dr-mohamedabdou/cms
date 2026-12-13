<?php

declare(strict_types=1);

namespace Cms\Scheduler;

use Cms\Foundation\Application;
use Cms\Foundation\Config\Config;
use Cms\Http\AfterResponseInterface;
use Cms\Maintenance\MaintenanceMode;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Runs the scheduler after a web response when nothing has run it for five
 * minutes (ADR-030), so a site without cron still publishes on time, within
 * minutes. Deciding reads one small file; there is no database query.
 *
 * @internal
 */
final readonly class PseudoCron implements AfterResponseInterface
{
    public const int STALE_AFTER_SECONDS = 300;

    public function __construct(
        private Application $app,
        private Config $config,
        private SchedulerLock $lock,
        private MaintenanceMode $maintenance,
        private ClockInterface $clock,
        private Scheduler $scheduler,
    ) {}

    public function shouldRun(ServerRequestInterface $request, ResponseInterface $response): bool
    {
        if (!$this->config->bool('scheduler.pseudo_cron', true) || !$this->app->isInstalled() || $this->maintenance->isActive()) {
            return false;
        }
        $beat = $this->lock->heartbeat();

        return $beat === null || $beat['at']->getTimestamp() <= $this->clock->now()->getTimestamp() - self::STALE_AFTER_SECONDS;
    }

    public function run(ServerRequestInterface $request, ResponseInterface $response): void
    {
        $this->scheduler->run(max(1, min(55, $this->config->int('scheduler.pseudo_cron_budget', 20))), TaskRun::PSEUDO_CRON);
    }
}
