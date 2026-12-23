<?php

declare(strict_types=1);

namespace Cms\Api\Http;

use Cms\Api\Content\ContentResource;
use Cms\Content\ContentAccess;
use Cms\Content\ContentService;
use Cms\Content\Item\ContentItem;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\ContentListQuery;
use Cms\Content\Item\ContentStatus;
use Cms\Content\Item\RevisionRepository;
use Cms\Content\Item\TrashService;
use Cms\Content\Type\ContentType;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Content\Workflow\Transition;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Exception\HttpException;
use Cms\Http\Exception\NotFoundHttpException;
use Cms\Http\Response\Responses;
use Cms\Routing\Resolution;
use Cms\Routing\RouteResolver;
use Cms\Theme\PublicContent;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * /api/v1/content (API_DOCUMENTATION.md §2.2). Reads follow
 * ContentResource's visibility rules; writes go through the content
 * services, which check the token user's permissions within its scopes.
 * Items of another type than the one in the path answer 404.
 */
final readonly class ContentController
{
    /** Input keys the API accepts on create and update. */
    private const array INPUT = ['title', 'slug', 'excerpt', 'fields', 'blocks', 'parent', 'menu_order', 'template', 'terms', 'visibility', 'seo'];

    public function __construct(
        private ApiRequest $api,
        private Responses $responses,
        private ContentResource $resource,
        private ContentTypeRepository $types,
        private ContentItemRepository $items,
        private RevisionRepository $revisions,
        private ContentService $content,
        private ContentAccess $access,
        private WorkflowService $workflow,
        private TrashService $trash,
        private PublicContent $public,
        private RouteResolver $resolver,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->type($request);
        $language = $this->api->language($request);
        $page = $this->api->page($request);
        [$where, $sort] = $this->fieldFilters($request);
        try {
            $fields = $this->public->filter([$type->key], $where, $sort, 'filter');
        } catch (ValidationException $e) {
            throw new HttpException(400, 'Unknown or unindexed field, or a value of the wrong kind, in filter or sort: ' . implode(', ', array_keys($e->errors)) . '.');
        }
        if ($this->resource->privileged()) {
            $status = $this->filter($request, 'status');
            if ($status !== null && !in_array($status, ContentStatus::ALL, true)) {
                throw new HttpException(400, 'Unknown status filter.');
            }
            $result = $this->items->list(new ContentListQuery(
                $type->id,
                $language,
                $status === ContentStatus::TRASH ? null : $status,
                trash: $status === ContentStatus::TRASH,
                search: mb_substr($this->api->query($request, 'q'), 0, 100),
                sort: $sort === 'title' ? 'title' : 'updated',
                limit: $page['limit'],
                offset: $page['offset'],
                fields: $fields,
            ));
        } else {
            if (!$type->isRoutable) {
                throw new NotFoundHttpException();
            }
            $result = $this->public->list($language, [$type->key], null, mb_substr($this->api->query($request, 'q'), 0, 100), $page['limit'], $page['offset'], $fields, $sort);
        }

        return $this->responses->json([
            'data' => $this->resource->many($result['items']),
            'meta' => ['language' => $language, 'total' => $result['total'], 'next_cursor' => ApiRequest::nextCursor($page['offset'], $page['limit'], $result['total'])],
        ]);
    }

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $item = $this->item($request);

        return $this->one($item);
    }

    public function byPath(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->type($request);
        $path = $this->api->query($request, 'path');
        if ($path === '' || !str_starts_with($path, '/') || strlen($path) > 2000 || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            throw new HttpException(400, 'path must be a site-relative path starting with "/".');
        }
        $resolution = $this->resolver->resolve($path);
        $item = in_array($resolution->kind, [Resolution::ITEM, Resolution::HOME], true) ? $resolution->item : null;
        if ($item === null || $item->typeKey !== $type->key || !$this->resource->readable($item)) {
            throw new NotFoundHttpException();
        }

        return $this->one($item);
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->type($request);
        $body = $this->api->body($request);
        $language = is_string($body['language'] ?? null) ? $body['language'] : $this->api->language($request);
        $item = $this->content->create($type->key, $language, $this->input($body), new \DateTimeZone('UTC'));

        return $this->one($item, 201)->withHeader('Location', '/api/v1/content/' . $type->key . '/' . $item->uuid);
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $item = $this->editable($request);
        $revision = $this->api->ifMatch($request);
        if ($revision !== $item->revisionCount) {
            throw new HttpException(412, 'The item has changed since that revision.', ['ETag' => ApiRequest::etag($item->revisionCount)]);
        }
        $body = $this->api->body($request);
        $saved = $this->content->save($item->uuid, ['revision' => $revision] + $this->input($body), new \DateTimeZone('UTC'));

        return $this->one($saved);
    }

    public function transition(ServerRequestInterface $request): ResponseInterface
    {
        $item = $this->editable($request);
        $body = $this->api->body($request);
        $key = $body['transition'] ?? null;
        $comment = $body['comment'] ?? '';
        if (!is_string($key) || $key === '') {
            throw ValidationException::single('transition', 'validation.required');
        }
        if (!is_string($comment) || mb_strlen($comment) > 2000) {
            throw ValidationException::single('comment', 'validation.too_long');
        }

        return $this->one($this->workflow->apply($item->uuid, $key, $comment));
    }

    public function revisions(ServerRequestInterface $request): ResponseInterface
    {
        $item = $this->editable($request);
        $page = $this->api->page($request);
        $data = [];
        foreach ($this->revisions->forItem($item->id, $page['limit'], $page['offset']) as $revision) {
            $data[] = [
                'uuid' => $revision->uuid,
                'number' => $revision->number,
                'title' => $revision->title,
                'note' => $revision->note,
                'author' => $revision->authorName,
                'created_at' => ContentResource::date($revision->createdAt),
                'current' => $revision->id === $item->currentRevisionId,
                'published' => $revision->id === $item->publishedRevisionId,
            ];
        }

        return $this->responses->json([
            'data' => $data,
            'meta' => ['total' => $item->revisionCount, 'next_cursor' => ApiRequest::nextCursor($page['offset'], $page['limit'], $item->revisionCount)],
        ]);
    }

    public function translate(ServerRequestInterface $request): ResponseInterface
    {
        $item = $this->editable($request);
        $language = $this->api->body($request)['language'] ?? null;
        if (!is_string($language) || $language === '') {
            throw ValidationException::single('language', 'validation.required');
        }
        $translation = $this->content->translate($item->uuid, $language);

        return $this->one($translation, 201)->withHeader('Location', '/api/v1/content/' . $translation->typeKey . '/' . $translation->uuid);
    }

    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        $item = $this->editable($request);
        $this->trash->trash($item->uuid);

        return $this->responses->empty(204);
    }

    /**
     * The workflow transitions the actor may apply to an item.
     *
     * @return list<string>
     */
    private function transitions(ContentItem $item): array
    {
        if (!$this->resource->privileged()) {
            return [];
        }

        return array_values(array_map(static fn(Transition $t): string => $t->key, $this->workflow->available($item)));
    }

    private function one(ContentItem $item, int $status = 200): ResponseInterface
    {
        $data = $this->resource->present($item);
        if ($this->resource->privileged()) {
            $data['transitions'] = $this->transitions($item);
        }

        return $this->responses->json(['data' => $data], $status)->withHeader('ETag', ApiRequest::etag($item->revisionCount));
    }

    private function type(ServerRequestInterface $request): ContentType
    {
        return $this->types->find($this->api->parameter($request, 'type')) ?? throw new NotFoundHttpException();
    }

    private function item(ServerRequestInterface $request): ContentItem
    {
        $type = $this->type($request);
        $item = $this->resource->find($this->api->parameter($request, 'uuid'));
        if ($item === null || $item->typeKey !== $type->key) {
            throw new NotFoundHttpException();
        }

        return $item;
    }

    /**
     * An item the actor may edit. Others answer 404 when they may not see
     * it, and 403 otherwise.
     */
    private function editable(ServerRequestInterface $request): ContentItem
    {
        $item = $this->item($request);
        $type = $this->resource->typeOf($item) ?? throw new NotFoundHttpException();
        $this->access->assertEdit($type, $item);

        return $item;
    }

    /**
     * filter[field.{key}] (a value, "" for none, a list, or gte/gt/lte/lt)
     * and sort ("published", "title" or "field.{key}", "-" for descending).
     *
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function fieldFilters(ServerRequestInterface $request): array
    {
        $filter = $request->getQueryParams()['filter'] ?? [];
        $where = [];
        foreach (is_array($filter) ? $filter : [] as $name => $value) {
            if (is_string($name) && str_starts_with($name, 'field.')) {
                $where[substr($name, 6)] = $value === '' ? null : $value;
            }
        }
        $sort = $this->api->query($request, 'sort');
        $sort = $sort === '' ? '-published' : $sort;
        $descending = str_starts_with($sort, '-') ? '-' : '';
        $name = ltrim($sort, '-');
        if (str_starts_with($name, 'field.')) {
            $sort = $descending . substr($name, 6);
        } elseif (!in_array($name, ['published', 'title'], true)) {
            throw new HttpException(400, 'Unknown sort.');
        }

        return [$where, $sort];
    }

    private function filter(ServerRequestInterface $request, string $name): ?string
    {
        $filter = $request->getQueryParams()['filter'] ?? [];
        $value = is_array($filter) ? ($filter[$name] ?? null) : null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function input(array $body): array
    {
        $unknown = array_diff(array_keys($body), [...self::INPUT, 'language']);
        if ($unknown !== []) {
            throw new HttpException(400, 'Unknown properties: ' . implode(', ', array_slice($unknown, 0, 10)) . '.');
        }

        return array_intersect_key($body, array_flip(self::INPUT));
    }
}
