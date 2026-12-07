<?php

declare(strict_types=1);

namespace Cms\Admin;

use Cms\Admin\Http\Media\FolderController;
use Cms\Admin\Http\Media\MediaController;
use Cms\Contracts\Admin\AdminMenuItem;
use Cms\Contracts\Admin\AdminMenuProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\RouteProviderInterface;
use Cms\Media\MediaPermissions;

/**
 * Routes and navigation of the media library (ADR-026). Item routes require
 * `media.view`; the service checks ownership, `media.edit_any`,
 * `media.delete` and `media.private`. The file route serves private files
 * and requires `media.private`.
 */
final class MediaAdminServiceProvider implements ServiceProviderInterface, RouteProviderInterface, AdminMenuProviderInterface
{
    public const string VARIANT = '{variant:[a-z][a-z0-9_]{0,31}}';

    public function definitions(): array
    {
        return [];
    }

    public function routes(RouteCollector $routes): void
    {
        $view = MediaPermissions::VIEW;
        $item = '/admin/media/' . AdminServiceProvider::UUID;
        $routes->get('/admin/media', [MediaController::class, 'index'], permission: $view, name: 'admin.media');
        $routes->get('/admin/media/upload', [MediaController::class, 'create'], permission: MediaPermissions::UPLOAD);
        $routes->post('/admin/media', [MediaController::class, 'store'], permission: MediaPermissions::UPLOAD);
        $routes->get('/admin/media/picker', [MediaController::class, 'picker'], permission: $view);
        $routes->get($item, [MediaController::class, 'edit'], permission: $view);
        $routes->post($item, [MediaController::class, 'update'], permission: $view);
        $routes->post($item . '/delete', [MediaController::class, 'delete'], permission: $view);
        $routes->get($item . '/file', [MediaController::class, 'file'], permission: MediaPermissions::PRIVATE);
        $routes->get($item . '/file/' . self::VARIANT, [MediaController::class, 'file'], permission: MediaPermissions::PRIVATE);

        $folders = MediaPermissions::EDIT_ANY;
        $folder = '/admin/media/folders/' . AdminServiceProvider::UUID;
        $routes->get('/admin/media/folders', [FolderController::class, 'index'], permission: $folders, name: 'admin.media.folders');
        $routes->post('/admin/media/folders', [FolderController::class, 'store'], permission: $folders);
        $routes->get($folder, [FolderController::class, 'edit'], permission: $folders);
        $routes->post($folder, [FolderController::class, 'update'], permission: $folders);
        $routes->post($folder . '/delete', [FolderController::class, 'delete'], permission: $folders);
    }

    public function adminMenu(): array
    {
        $section = AdminMenuItem::SECTION_CONTENT;

        return [
            new AdminMenuItem('core.media', 'admin.menu.media', '/admin/media', MediaPermissions::VIEW, $section, 35),
        ];
    }
}
