<?php

declare(strict_types=1);

namespace Cms\Api\Content;

use Cms\Content\ContentService;
use Cms\Extension\Runtime\Services\ContentGatewayInterface;
use Cms\Theme\PublicContent;

/**
 * Content for plugins (Extension API ContentAccess), in the REST API's
 * representation and under the acting user's permissions.
 *
 * @internal
 */
final readonly class ContentGateway implements ContentGatewayInterface
{
    public function __construct(
        private ContentResource $resource,
        private ContentService $content,
        private PublicContent $public,
    ) {}

    public function find(string $uuid): ?array
    {
        $item = $this->resource->find($uuid);

        return $item === null ? null : $this->resource->present($item);
    }

    public function latest(string $type, string $language, int $limit): array
    {
        return $this->resource->many($this->public->list($language, [$type], null, '', $limit, 0)['items']);
    }

    public function query(string $type, string $language, array $where, string $sort, int $limit, int $offset): array
    {
        $result = $this->public->list($language, [$type], null, '', $limit, $offset, $this->public->filter([$type], $where, $sort), $sort);

        return ['items' => $this->resource->many($result['items']), 'total' => $result['total']];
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
