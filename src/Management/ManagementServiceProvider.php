<?php

declare(strict_types=1);

namespace Cms\Management;

use Cms\Console\CommandProviderInterface;
use Cms\Contracts\Auth\PermissionProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Middleware\MiddlewareProviderInterface;
use Cms\Http\Middleware\MiddlewareStack;
use Cms\Http\Routing\Route;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\RouteProviderInterface;
use Cms\Management\Http\ManagementApiController;
use Cms\Management\Http\ManagementMiddleware;
use Cms\Management\Http\PairingController;
use Cms\Scheduler\Frequency;
use Cms\Scheduler\ScheduledTask;
use Cms\Scheduler\TaskProviderInterface;

/**
 * Management API v1: pairing and read-only endpoints (Phase 11, ADR-030).
 *
 * The routes are `public` for the RBAC layer because no user signs in here:
 * ManagementMiddleware authenticates every request by its signature (or, for
 * pairing, by the one-time code) and checks the endpoint's scope.
 */
final class ManagementServiceProvider implements
    ServiceProviderInterface,
    PermissionProviderInterface,
    RouteProviderInterface,
    MiddlewareProviderInterface,
    CommandProviderInterface,
    TaskProviderInterface
{
    /** After routing (100), before authorization (50), beside the content API's middleware (75). */
    public const int MIDDLEWARE_PRIORITY = 74;

    public function definitions(): array
    {
        return [];
    }

    public function permissions(): array
    {
        return ManagementPermissions::definitions();
    }

    public function middleware(MiddlewareStack $stack): void
    {
        $stack->add(ManagementMiddleware::class, self::MIDDLEWARE_PRIORITY);
    }

    public function routes(RouteCollector $routes): void
    {
        $public = Route::PUBLIC;
        $prefix = '/api/manage/v1';
        $routes->post($prefix . '/pairing', [PairingController::class, 'pair'], permission: $public, name: 'management.pairing');
        $routes->delete($prefix . '/pairing', [ManagementApiController::class, 'unpair'], permission: $public, name: 'management.unpair');
        $routes->get($prefix . '/identity', [ManagementApiController::class, 'identity'], permission: $public, name: 'management.identity');
        $routes->get($prefix . '/health', [ManagementApiController::class, 'health'], permission: $public, name: 'management.health');
        $routes->get($prefix . '/versions', [ManagementApiController::class, 'versions'], permission: $public, name: 'management.versions');
        $routes->get($prefix . '/backups', [ManagementApiController::class, 'backups'], permission: $public, name: 'management.backups');
        $routes->get($prefix . '/license', [ManagementApiController::class, 'license'], permission: $public, name: 'management.license');
    }

    public function commands(): array
    {
        return [Command\ManagementPeersCommand::class, Command\ManagementRevokeCommand::class];
    }

    public function scheduledTasks(): array
    {
        return [
            new ScheduledTask('management.prune', Frequency::Daily, [Task\ManagementRetentionTask::class, '__invoke'], 200, 'Removes expired management nonces and pairing codes.'),
        ];
    }
}
