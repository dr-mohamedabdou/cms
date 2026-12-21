<?php

declare(strict_types=1);

namespace Cms\Admin;

use Cms\Admin\Http\Content\ContentController;
use Cms\Admin\Http\Content\ContentTypeController;
use Cms\Admin\Http\Content\FieldGroupController;
use Cms\Admin\Http\Content\OwnershipController;
use Cms\Admin\Http\Content\TaxonomyController;
use Cms\Admin\Http\Content\TermController;
use Cms\Content\ContentPermissions;
use Cms\Contracts\Admin\AdminMenuItem;
use Cms\Contracts\Admin\AdminMenuProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\RouteProviderInterface;

/**
 * Routes and navigation of the content administration (ADR-025). Every
 * content route requires `content.view`; the services check the per-type
 * permissions and ownership.
 */
final class ContentAdminServiceProvider implements ServiceProviderInterface, RouteProviderInterface, AdminMenuProviderInterface
{
    public const string TYPE = '{type:[a-z][a-z0-9_]{0,63}}';
    public const string KEY = '{key:[a-z][a-z0-9_]{0,63}}';
    public const string REVISION = '{revision:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}}';

    public function definitions(): array
    {
        return [];
    }

    public function routes(RouteCollector $routes): void
    {
        $view = ContentPermissions::VIEW;
        $uuid = AdminServiceProvider::UUID;
        $item = '/admin/content/' . self::TYPE . '/' . $uuid;
        $routes->get('/admin/content', [ContentController::class, 'overview'], permission: $view, name: 'admin.content');
        $routes->get('/admin/content/' . self::TYPE, [ContentController::class, 'index'], permission: $view, name: 'admin.content.index');
        $routes->get('/admin/content/' . self::TYPE . '/new', [ContentController::class, 'create'], permission: $view);
        $routes->post('/admin/content/' . self::TYPE, [ContentController::class, 'store'], permission: $view);
        $routes->get($item, [ContentController::class, 'edit'], permission: $view, name: 'admin.content.edit');
        $routes->post($item, [ContentController::class, 'update'], permission: $view);
        $routes->post($item . '/transition', [ContentController::class, 'transition'], permission: $view);
        $routes->post($item . '/trash', [ContentController::class, 'trash'], permission: $view);
        $routes->post($item . '/restore', [ContentController::class, 'restore'], permission: $view);
        $routes->post($item . '/purge', [ContentController::class, 'purge'], permission: ContentPermissions::PURGE);
        $routes->post($item . '/translate', [ContentController::class, 'translate'], permission: $view);
        $routes->get($item . '/revisions', [ContentController::class, 'revisions'], permission: $view);
        $routes->post($item . '/revisions/' . self::REVISION . '/restore', [ContentController::class, 'restoreRevision'], permission: $view);
        $routes->get($item . '/preview', [ContentController::class, 'preview'], permission: $view);
        $routes->post($item . '/owner', [OwnershipController::class, 'item'], permission: ContentPermissions::TRANSFER);
        $routes->get('/admin/users/' . $uuid . '/content', [OwnershipController::class, 'show'], permission: ContentPermissions::TRANSFER, name: 'admin.users.content');
        $routes->post('/admin/users/' . $uuid . '/content', [OwnershipController::class, 'transfer'], permission: ContentPermissions::TRANSFER);

        $terms = ContentPermissions::TAXONOMIES_MANAGE;
        $routes->get('/admin/taxonomies', [TermController::class, 'overview'], permission: $terms, name: 'admin.taxonomies');
        $routes->get('/admin/taxonomies/' . self::KEY, [TermController::class, 'index'], permission: $terms);
        $routes->post('/admin/taxonomies/' . self::KEY . '/terms', [TermController::class, 'store'], permission: $terms);
        $routes->get('/admin/terms/' . $uuid, [TermController::class, 'edit'], permission: $terms);
        $routes->post('/admin/terms/' . $uuid, [TermController::class, 'update'], permission: $terms);
        $routes->post('/admin/terms/' . $uuid . '/delete', [TermController::class, 'delete'], permission: $terms);

        $schema = ContentPermissions::TYPES_MANAGE;
        foreach (['types' => ContentTypeController::class, 'field-groups' => FieldGroupController::class, 'taxonomies' => TaxonomyController::class] as $path => $controller) {
            $base = '/admin/schema/' . $path;
            $routes->get($base, [$controller, 'index'], permission: $schema, name: 'admin.schema.' . $path);
            $routes->get($base . '/new', [$controller, 'create'], permission: $schema);
            $routes->post($base, [$controller, 'store'], permission: $schema);
            $routes->get($base . '/' . self::KEY, [$controller, 'edit'], permission: $schema);
            $routes->post($base . '/' . self::KEY, [$controller, 'update'], permission: $schema);
            $routes->post($base . '/' . self::KEY . '/delete', [$controller, 'delete'], permission: $schema);
        }
    }

    public function adminMenu(): array
    {
        $section = AdminMenuItem::SECTION_CONTENT;

        return [
            new AdminMenuItem('core.content', 'admin.menu.content', '/admin/content', ContentPermissions::VIEW, $section, 0),
            new AdminMenuItem('core.content.pages', 'admin.menu.pages', '/admin/content/page', ContentPermissions::VIEW, $section, 10),
            new AdminMenuItem('core.content.posts', 'admin.menu.posts', '/admin/content/post', ContentPermissions::VIEW, $section, 20),
            new AdminMenuItem('core.content.reusable_blocks', 'admin.menu.reusable_blocks', '/admin/content/reusable_block', ContentPermissions::VIEW, $section, 30),
            new AdminMenuItem('core.taxonomies', 'admin.menu.taxonomies', '/admin/taxonomies', ContentPermissions::TAXONOMIES_MANAGE, $section, 40, ['/admin/terms']),
            new AdminMenuItem('core.schema', 'admin.menu.schema', '/admin/schema/types', ContentPermissions::TYPES_MANAGE, $section, 50, ['/admin/schema']),
        ];
    }
}
