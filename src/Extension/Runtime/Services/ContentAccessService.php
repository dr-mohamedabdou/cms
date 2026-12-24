<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime\Services;

use Cms\Content\ContentPermissions;
use Cms\Content\Item\ContentItem;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\ContentStatus;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Content\Workflow\WorkflowRepository;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Extension\Api\Capability;
use Cms\Extension\Api\CapabilityNotGrantedException;
use Cms\Extension\Api\ContentAccess;
use Cms\Foundation\Application;

/**
 * Content for plugins, in the REST API's representation and under the
 * acting user's permissions.
 *
 * @internal
 */
final readonly class ContentAccessService implements ContentAccess
{
    public function __construct(private string $slug, private bool $read, private bool $write, private Application $app) {}

    public function find(string $uuid): ?array
    {
        $this->require($this->read, Capability::CONTENT_READ);

        return $this->gateway()->find($uuid);
    }

    public function live(string $uuid): ?array
    {
        $this->require($this->read, Capability::CONTENT_READ);

        return $this->gateway()->live(strtolower($uuid));
    }

    public function liveMany(array $uuids): array
    {
        $this->require($this->read, Capability::CONTENT_READ);
        if (count($uuids) > 200) {
            throw new \InvalidArgumentException('liveMany() takes at most 200 UUIDs.');
        }

        return $uuids === [] ? [] : $this->gateway()->liveMany(array_values(array_unique(array_map(strtolower(...), $uuids))));
    }

    public function resolvePath(string $path): array
    {
        $this->require($this->read, Capability::CONTENT_READ);

        return $this->gateway()->resolvePath($path);
    }

    public function latest(string $type, string $language, int $limit = 10): array
    {
        $this->require($this->read, Capability::CONTENT_READ);

        return $this->gateway()->latest($type, $language, max(1, min($limit, 100)));
    }

    public function query(string $type, string $language, array $where = [], string $sort = '-published', int $limit = 10, int $offset = 0, string $search = ''): array
    {
        $this->require($this->read, Capability::CONTENT_READ);

        return $this->gateway()->query($type, $language, $where, $sort, max(1, min($limit, 50)), max(0, $offset), mb_substr(trim($search), 0, 100));
    }

    public function tree(string $type, string $language, ?string $root = null, int $depth = 6): array
    {
        $this->require($this->read, Capability::CONTENT_READ);

        return $this->gateway()->tree($type, $language, $root, max(0, min($depth, 10)));
    }

    public function terms(string $taxonomy, string $language): array
    {
        $this->require($this->read, Capability::CONTENT_READ);

        return $this->gateway()->terms($taxonomy, $language);
    }

    public function types(): array
    {
        $this->require($this->read, Capability::CONTENT_READ);
        $this->app->make(AuthorizerInterface::class)->authorize(ContentPermissions::VIEW);
        $workflows = $this->app->make(WorkflowRepository::class);
        $types = [];
        foreach ($this->app->make(ContentTypeRepository::class)->all() as $type) {
            $workflow = $workflows->find($type->workflowId);
            $types[] = [
                'key' => $type->key,
                'name' => $type->name,
                'hierarchical' => $type->isHierarchical,
                'review' => $workflow !== null && in_array(ContentStatus::IN_REVIEW, $workflow->states, true),
            ];
        }

        return $types;
    }

    public function outline(string $type, string $language, int $limit = 200): array
    {
        $this->require($this->read, Capability::CONTENT_READ);
        $this->app->make(AuthorizerInterface::class)->authorize(ContentPermissions::VIEW);
        $model = $this->app->make(ContentTypeRepository::class)->find($type);
        if ($model === null) {
            return [];
        }
        $items = $this->app->make(ContentItemRepository::class)->candidates([$model->id], $language, null, max(1, min(500, $limit)));
        $children = [];
        $present = [];
        foreach ($items as $item) {
            $present[$item->uuid] = true;
        }
        foreach ($items as $item) {
            $parent = $item->parentUuid !== null && isset($present[$item->parentUuid]) ? $item->parentUuid : '';
            $children[$parent][] = $item;
        }
        $outline = [];
        $walk = static function (string $parent, int $depth) use (&$walk, &$outline, $children): void {
            $level = $children[$parent] ?? [];
            usort($level, static fn(ContentItem $a, ContentItem $b): int => strcmp(mb_strtolower($a->title), mb_strtolower($b->title)));
            foreach ($level as $item) {
                $outline[] = ['uuid' => $item->uuid, 'group' => $item->translationGroup, 'title' => $item->title, 'depth' => $depth];
                if ($depth < 50) {
                    $walk($item->uuid, $depth + 1);
                }
            }
        };
        $walk('', 0);

        return $outline;
    }

    public function create(string $type, string $language, array $input): array
    {
        $this->require($this->write, Capability::CONTENT_WRITE);

        return $this->gateway()->create($type, $language, $input);
    }

    public function update(string $uuid, array $input): array
    {
        $this->require($this->write, Capability::CONTENT_WRITE);

        return $this->gateway()->update($uuid, $input);
    }

    private function gateway(): ContentGatewayInterface
    {
        return $this->app->make(ContentGatewayInterface::class);
    }

    private function require(bool $granted, string $capability): void
    {
        if (!$granted) {
            throw new CapabilityNotGrantedException($this->slug, $capability);
        }
    }
}
