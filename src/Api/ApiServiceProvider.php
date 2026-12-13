<?php

declare(strict_types=1);

namespace Cms\Api;

use Cms\Api\Content\ContentGateway;
use Cms\Api\Http\ApiAuthenticationMiddleware;
use Cms\Api\Http\ContentController;
use Cms\Api\Http\MediaController;
use Cms\Api\Http\MenuController;
use Cms\Api\Http\SearchController;
use Cms\Api\Http\SiteController;
use Cms\Api\Http\TaxonomyController;
use Cms\Console\CommandProviderInterface;
use Cms\Contracts\Auth\PermissionProviderInterface;
use Cms\Extension\Runtime\Services\ContentGatewayInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Middleware\MiddlewareProviderInterface;
use Cms\Http\Middleware\MiddlewareStack;
use Cms\Http\Routing\Route;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\RouteProviderInterface;
use Cms\Media\MediaPermissions;
use Cms\Scheduler\Frequency;
use Cms\Scheduler\ScheduledTask;
use Cms\Scheduler\TaskProviderInterface;
use Cms\Settings\SettingsProviderInterface;

use function DI\autowire;

/**
 * The content REST API v1 (ADR-029, API_DOCUMENTATION.md §2): token
 * authentication, the /api/v1 endpoints and the content gateway plugins
 * use. Content writes declare `authenticated`; the content services then
 * check the token user's permissions, capped by the token's scopes.
 */
final class ApiServiceProvider implements
    ServiceProviderInterface,
    PermissionProviderInterface,
    SettingsProviderInterface,
    RouteProviderInterface,
    MiddlewareProviderInterface,
    CommandProviderInterface,
    TaskProviderInterface
{
    /**
     * After routing (100), so unknown paths answer 404 without touching the
     * database, and before authorization (50), which needs the token's user.
     */
    public const int MIDDLEWARE_PRIORITY = 75;

    private const string TYPE = '{type:[a-z][a-z0-9_]{0,63}}';
    private const string UUID = '{uuid:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}}';

    public function definitions(): array
    {
        return [ContentGatewayInterface::class => autowire(ContentGateway::class)];
    }

    public function permissions(): array
    {
        return ApiPermissions::definitions();
    }

    public function settings(): array
    {
        return ApiSettings::definitions();
    }

    public function middleware(MiddlewareStack $stack): void
    {
        $stack->add(ApiAuthenticationMiddleware::class, self::MIDDLEWARE_PRIORITY);
    }

    public function commands(): array
    {
        return [Command\TokenCreateCommand::class];
    }

    public function scheduledTasks(): array
    {
        return [
            new ScheduledTask('api.idempotency_prune', Frequency::Daily, [Idempotency\IdempotencyRetentionTask::class, '__invoke'], 200, 'Removes Idempotency-Key records older than 24 hours.'),
        ];
    }

    public function routes(RouteCollector $routes): void
    {
        $public = Route::PUBLIC;
        $signedIn = Route::AUTHENTICATED;
        $type = '/api/v1/content/' . self::TYPE;
        $item = $type . '/' . self::UUID;

        $routes->get('/api/v1/site', [SiteController::class, 'site'], permission: $public, name: 'api.site');
        $routes->get('/api/v1/types', [SiteController::class, 'types'], permission: $public, name: 'api.types');
        $routes->get($type, [ContentController::class, 'index'], permission: $public, name: 'api.content');
        $routes->get($type . '/by-path', [ContentController::class, 'byPath'], permission: $public);
        $routes->get($item, [ContentController::class, 'show'], permission: $public);
        $routes->post($type, [ContentController::class, 'create'], permission: $signedIn);
        $routes->patch($item, [ContentController::class, 'update'], permission: $signedIn);
        $routes->delete($item, [ContentController::class, 'delete'], permission: $signedIn);
        $routes->post($item . '/transitions', [ContentController::class, 'transition'], permission: $signedIn);
        $routes->get($item . '/revisions', [ContentController::class, 'revisions'], permission: $signedIn);
        $routes->post($item . '/translations', [ContentController::class, 'translate'], permission: $signedIn);
        $routes->get('/api/v1/taxonomies/{taxonomy:[a-z][a-z0-9_]{0,63}}/terms', [TaxonomyController::class, 'terms'], permission: $public);
        $routes->get('/api/v1/menus/{location:[a-z][a-z0-9_-]{0,63}}', [MenuController::class, 'show'], permission: $public);
        $routes->get('/api/v1/media', [MediaController::class, 'index'], permission: MediaPermissions::VIEW);
        $routes->post('/api/v1/media', [MediaController::class, 'upload'], permission: MediaPermissions::UPLOAD);
        $routes->get('/api/v1/search', [SearchController::class, 'search'], permission: $public);
    }
}
