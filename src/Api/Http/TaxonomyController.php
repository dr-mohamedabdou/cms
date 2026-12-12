<?php

declare(strict_types=1);

namespace Cms\Api\Http;

use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Http\Exception\NotFoundHttpException;
use Cms\Http\Response\Responses;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * /api/v1/taxonomies/{taxonomy}/terms: the terms of a taxonomy in one
 * language, parents before children.
 */
final readonly class TaxonomyController
{
    public function __construct(private ApiRequest $api, private Responses $responses, private TaxonomyRepository $taxonomies) {}

    public function terms(ServerRequestInterface $request): ResponseInterface
    {
        $taxonomy = $this->taxonomies->find($this->api->parameter($request, 'taxonomy')) ?? throw new NotFoundHttpException();
        $language = $this->api->language($request);
        $data = [];
        foreach ($this->taxonomies->terms($taxonomy->id, $language) as $term) {
            $data[] = [
                'uuid' => $term->uuid,
                'name' => $term->name,
                'slug' => $term->slug,
                'description' => $term->description,
                'parent' => $term->parentUuid,
                'translation_group' => $term->translationGroup,
            ];
        }

        return $this->responses->json(['data' => $data, 'meta' => ['taxonomy' => $taxonomy->key, 'language' => $language]]);
    }
}
