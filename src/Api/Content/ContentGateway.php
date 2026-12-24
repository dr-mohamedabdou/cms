<?php

declare(strict_types=1);

namespace Cms\Api\Content;

use Cms\Content\ContentService;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Extension\Runtime\Services\ContentGatewayInterface;
use Cms\Seo\PathInspector;
use Cms\Theme\PublicContent;

/**
 * Content for plugins (Extension API ContentAccess), in the REST API's
 * representation and under the acting user's permissions.
 *
 * @internal
 */
final readonly class ContentGateway implements ContentGatewayInterface
{
    /** Terms in one terms() answer (ADR-040). */
    public const int MAX_TERMS = 500;

    public function __construct(
        private ContentResource $resource,
        private ContentService $content,
        private PublicContent $public,
        private TaxonomyRepository $taxonomies,
        private PathInspector $paths,
    ) {}

    public function find(string $uuid): ?array
    {
        $item = $this->resource->find($uuid);

        return $item === null ? null : $this->resource->present($item);
    }

    public function live(string $uuid): ?array
    {
        return $this->resource->presentLive($uuid);
    }

    public function liveMany(array $uuids): array
    {
        return $this->resource->presentLiveMany($uuids);
    }

    public function resolvePath(string $path): array
    {
        return $this->paths->inspect($path);
    }

    public function latest(string $type, string $language, int $limit): array
    {
        return $this->resource->many($this->public->list($language, [$type], null, '', $limit, 0)['items'], true);
    }

    public function query(string $type, string $language, array $where, string $sort, int $limit, int $offset, string $search = ''): array
    {
        $split = $this->public->termSets([$type], $language, $where);
        $result = $this->public->list($language, [$type], null, $search, $limit, $offset, $this->public->filter([$type], $split['where'], $sort), $sort, $split['terms']);

        return ['items' => $this->resource->many($result['items'], true), 'total' => $result['total']];
    }

    public function tree(string $type, string $language, ?string $root, int $depth): array
    {
        $tree = $this->public->tree($language, $type, $root, $depth);
        $items = $this->resource->many(array_column($tree, 'item'), true);
        $result = [];
        foreach ($tree as $i => $entry) {
            $result[] = $items[$i] + ['parent' => $entry['item']->parentUuid, 'depth' => $entry['depth']];
        }

        return $result;
    }

    public function terms(string $taxonomy, string $language): array
    {
        $model = $this->taxonomies->find($taxonomy);
        if ($model === null) {
            return [];
        }
        $terms = [];
        foreach (array_slice($this->taxonomies->terms($model->id, $language), 0, self::MAX_TERMS) as $term) {
            $terms[] = ['uuid' => $term->uuid, 'name' => $term->name, 'slug' => $term->slug, 'parent' => $term->parentUuid, 'depth' => $term->depth];
        }

        return $terms;
    }

    public function create(string $type, string $language, array $input): array
    {
        return $this->resource->present($this->content->create($type, $language, $input, new \DateTimeZone('UTC')));
    }

    public function update(string $uuid, array $input): array
    {
        if (!isset($input['revision'])) {
            // Plugins that do not track revisions write over the current one.
            $input['revision'] = $this->content->require($uuid)->revisionCount;
        }

        return $this->resource->present($this->content->save($uuid, $input, new \DateTimeZone('UTC')));
    }
}
