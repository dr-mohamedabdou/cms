<?php

declare(strict_types=1);

namespace Cms\Api\Http;

use Cms\Api\Content\ContentResource;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Http\Exception\HttpException;
use Cms\Http\Response\Responses;
use Cms\Search\SearchService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * /api/v1/search?q=&type=: live, public items of routable types that match
 * every word of the query, best match first (ADR-034). Each item carries a
 * snippet as segments of text, marked where they matched.
 */
final readonly class SearchController
{
    public function __construct(
        private ApiRequest $api,
        private Responses $responses,
        private SearchService $search,
        private ContentTypeRepository $types,
        private ContentResource $resource,
    ) {}

    public function search(ServerRequestInterface $request): ResponseInterface
    {
        $query = $this->api->query($request, 'q');
        if (mb_strlen($query) < 2 || mb_strlen($query) > 100) {
            throw new HttpException(400, 'q must be 2 to 100 characters long.');
        }
        $language = $this->api->language($request);
        $page = $this->api->page($request);
        $type = $this->api->query($request, 'type');
        if ($type !== '') {
            $definition = $this->types->find($type);
            if ($definition === null || !$definition->isRoutable) {
                throw new HttpException(400, 'type must be the key of a content type with public URLs.');
            }
        }
        $result = $this->search->search($query, $language, $type === '' ? [] : [$type], $page['limit'], $page['offset']);
        $data = $this->resource->many($result->items());
        foreach ($result->hits as $index => $hit) {
            $data[$index]['snippet'] = $hit['snippet'];
        }

        return $this->responses->json([
            'data' => $data,
            'meta' => ['language' => $language, 'total' => $result->total, 'next_cursor' => ApiRequest::nextCursor($page['offset'], $page['limit'], $result->total)],
        ]);
    }
}
