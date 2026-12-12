<?php

declare(strict_types=1);

namespace Cms\Api\Http;

use Cms\Api\Content\ContentResource;
use Cms\Http\Exception\HttpException;
use Cms\Http\Response\Responses;
use Cms\Theme\PublicContent;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * /api/v1/search?q=: live, public items of every routable type whose title
 * or excerpt contains the query, newest first.
 */
final readonly class SearchController
{
    public function __construct(
        private ApiRequest $api,
        private Responses $responses,
        private PublicContent $public,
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
        $result = $this->public->list($language, [], null, $query, $page['limit'], $page['offset']);

        return $this->responses->json([
            'data' => $this->resource->many($result['items']),
            'meta' => ['language' => $language, 'total' => $result['total'], 'next_cursor' => ApiRequest::nextCursor($page['offset'], $page['limit'], $result['total'])],
        ]);
    }
}
