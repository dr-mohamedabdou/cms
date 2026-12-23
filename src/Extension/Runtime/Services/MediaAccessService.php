<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime\Services;

use Cms\Extension\Api\MediaAccess;
use Cms\Foundation\Application;
use Cms\Media\MediaPresenter;
use Cms\Media\MediaRepository;

/**
 * Public media items for plugins; private items are never returned.
 *
 * @internal
 */
final readonly class MediaAccessService implements MediaAccess
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    public function __construct(private Application $app) {}

    public function find(string $uuid, string $language): ?array
    {
        $uuid = strtolower($uuid);
        if (preg_match(self::UUID, $uuid) !== 1) {
            return null;
        }
        $item = $this->app->make(MediaRepository::class)->find($uuid);
        if ($item === null || $item->isPrivate()) {
            return null;
        }
        $view = $this->app->make(MediaPresenter::class)->present($item, $language);

        return [
            'uuid' => $view['uuid'],
            'kind' => $view['kind'],
            'extension' => $view['extension'],
            'mime' => $view['mime'],
            'size' => $view['size'],
            'url' => $view['url'],
            'title' => $view['title'],
            'alt' => $view['alt'],
            'width' => $view['width'],
            'height' => $view['height'],
        ];
    }
}
