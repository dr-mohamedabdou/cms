<?php

declare(strict_types=1);

namespace Cms\Admin\Http\Content;

use Cms\Admin\Http\AdminPage;
use Cms\Content\Schema\TaxonomyService;
use Cms\Content\Taxonomy\Taxonomy;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Exception\NotFoundHttpException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Taxonomy definitions (`content_types.manage`, ADR-025). Their terms are
 * managed by TermController.
 */
final readonly class TaxonomyController
{
    public function __construct(
        private AdminPage $page,
        private TaxonomyRepository $taxonomies,
        private TaxonomyService $service,
        private ContentTypeRepository $types,
        private TranslatorInterface $translator,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        return $this->page->render($request, 'admin/schema/taxonomies.html.twig', [
            'page_title' => 'schema.title',
            'tab' => 'taxonomies',
            'taxonomies' => $this->taxonomies->all(),
            'type_names' => $this->typeNames($request),
            'locale' => $this->page->locale($request),
        ]);
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        return $this->form($request, null, ['key' => '', 'name' => [], 'url_base' => [], 'hierarchical' => false, 'types' => []]);
    }

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        $values = $this->values($request);
        try {
            $taxonomy = $this->service->create($values);
        } catch (ValidationException $e) {
            return $this->form($request, null, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'schema.taxonomy.created', ['name' => $taxonomy->name($this->page->locale($request))]);

        return $this->page->redirect($request, '/admin/schema/taxonomies/' . $taxonomy->key);
    }

    public function edit(ServerRequestInterface $request): ResponseInterface
    {
        $taxonomy = $this->target($request);

        return $this->form($request, $taxonomy, [
            'key' => $taxonomy->key, 'name' => $taxonomy->name, 'url_base' => $taxonomy->urlBase,
            'hierarchical' => $taxonomy->isHierarchical, 'types' => $taxonomy->contentTypes,
        ]);
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $taxonomy = $this->target($request);
        $values = ['key' => $taxonomy->key] + $this->values($request);
        try {
            $this->service->update($taxonomy->key, $values);
        } catch (ValidationException $e) {
            return $this->form($request, $taxonomy, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'schema.taxonomy.saved', ['name' => $taxonomy->name($this->page->locale($request))]);

        return $this->page->redirect($request, '/admin/schema/taxonomies/' . $taxonomy->key);
    }

    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        $taxonomy = $this->target($request);
        $back = '/admin/schema/taxonomies/' . $taxonomy->key;
        if (($redirect = $this->page->requireSudo($request, $back)) !== null) {
            return $redirect;
        }
        try {
            $this->service->delete($taxonomy->key);
        } catch (ValidationException $e) {
            foreach ($e->errors as $error) {
                $this->page->flash($request, 'danger', $error);
            }

            return $this->page->redirect($request, $back);
        }
        $this->page->flash($request, 'success', 'schema.taxonomy.deleted', ['name' => $taxonomy->name($this->page->locale($request))]);

        return $this->page->redirect($request, '/admin/schema/taxonomies');
    }

    /**
     * @return array<string, mixed>
     */
    private function values(ServerRequestInterface $request): array
    {
        return [
            'key' => strtolower(trim($this->page->input($request, 'key'))),
            'name' => $this->page->inputMap($request, 'name'),
            'url_base' => $this->page->inputMap($request, 'url_base'),
            'hierarchical' => $this->page->input($request, 'hierarchical') === '1',
            'types' => $this->page->inputList($request, 'types'),
        ];
    }

    private function target(ServerRequestInterface $request): Taxonomy
    {
        return $this->taxonomies->find($this->page->parameter($request, 'key')) ?? throw new NotFoundHttpException();
    }

    /**
     * @return array<string, string> content type key => name
     */
    private function typeNames(ServerRequestInterface $request): array
    {
        $locale = $this->page->locale($request);
        $names = [];
        foreach ($this->types->all() as $type) {
            $names[$type->key] = $type->plural($locale);
        }

        return $names;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, string> $errors
     */
    private function form(ServerRequestInterface $request, ?Taxonomy $taxonomy, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $types = [];
        foreach ($this->typeNames($request) as $key => $name) {
            $types[] = ['value' => $key, 'label' => $name, 'code' => $key];
        }
        $heading = $taxonomy === null
            ? $this->translator->translate('schema.taxonomy.new', [], $locale)
            : $this->translator->translate('schema.taxonomy.edit', ['name' => $taxonomy->name($locale)], $locale);

        return $this->page->render($request, 'admin/schema/taxonomy_form.html.twig', [
            'heading' => $heading,
            'tab' => 'taxonomies',
            'taxonomy' => $taxonomy,
            'values' => $values,
            'errors' => $errors,
            'type_options' => $types,
            'text_languages' => $this->translator->available(),
            'breadcrumbs' => [
                ['label' => $this->translator->translate('schema.title', [], $locale), 'path' => '/admin/schema/taxonomies'],
                ['label' => $heading, 'path' => ''],
            ],
        ], $status);
    }
}
