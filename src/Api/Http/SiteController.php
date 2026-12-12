<?php

declare(strict_types=1);

namespace Cms\Api\Http;

use Cms\Content\Field\FieldGroupRepository;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\Site\SiteContext;
use Cms\Http\Response\Responses;
use Cms\I18n\LanguageRepository;
use Cms\Theme\ThemeRegistry;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * /api/v1/site and /api/v1/types: what a client needs to know about the
 * site and its content model. Only public parts are shown: no settings,
 * permissions or internal identifiers.
 */
final readonly class SiteController
{
    public function __construct(
        private ApiRequest $api,
        private Responses $responses,
        private SiteContext $site,
        private LanguageRepository $languages,
        private ContentTypeRepository $types,
        private FieldGroupRepository $fields,
        private TaxonomyRepository $taxonomies,
        private ThemeRegistry $themes,
    ) {}

    public function site(ServerRequestInterface $request): ResponseInterface
    {
        $languages = [];
        foreach ($this->languages->enabled() as $language) {
            $languages[] = ['code' => $language->code, 'name' => $language->name, 'native_name' => $language->nativeName, 'direction' => $language->direction];
        }

        return $this->responses->json(['data' => [
            'name' => $this->site->name,
            'base_url' => rtrim($this->site->baseUrl, '/'),
            'default_language' => $this->site->defaultLanguage,
            'languages' => $languages,
            'timezone' => $this->site->timezone,
            'menu_locations' => array_keys($this->themes->active()?->menuLocations() ?? []),
            'api_version' => 'v1',
        ]]);
    }

    public function types(ServerRequestInterface $request): ResponseInterface
    {
        $language = $this->api->language($request);
        $data = [];
        foreach ($this->types->all() as $type) {
            $fields = [];
            foreach ($this->fields->fieldsFor($type->key) as $field) {
                $fields[] = [
                    'key' => $field->key,
                    'type' => $field->type,
                    'label' => $field->label($language),
                    'required' => $field->required,
                    'translatable' => $field->translatable,
                ];
            }
            $taxonomies = [];
            foreach ($this->taxonomies->forType($type->key) as $taxonomy) {
                $taxonomies[] = ['key' => $taxonomy->key, 'name' => $taxonomy->name($language), 'hierarchical' => $taxonomy->isHierarchical];
            }
            $data[] = [
                'key' => $type->key,
                'name' => $type->name($language),
                'plural' => $type->plural($language),
                'routable' => $type->isRoutable,
                'hierarchical' => $type->isHierarchical,
                'supports' => array_values(array_intersect($type->supports, \Cms\Content\Type\ContentType::FEATURES)),
                'fields' => $fields,
                'taxonomies' => $taxonomies,
            ];
        }

        return $this->responses->json(['data' => $data, 'meta' => ['language' => $language]]);
    }
}
