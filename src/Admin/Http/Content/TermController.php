<?php

declare(strict_types=1);

namespace Cms\Admin\Http\Content;

use Cms\Admin\Http\AdminPage;
use Cms\Content\Taxonomy\Taxonomy;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Content\Taxonomy\Term;
use Cms\Content\Taxonomy\TermService;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Exception\NotFoundHttpException;
use Cms\I18n\LanguageRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Terms of a taxonomy, per content language (`taxonomies.manage`, ADR-025).
 */
final readonly class TermController
{
    public function __construct(
        private AdminPage $page,
        private TaxonomyRepository $taxonomies,
        private TermService $terms,
        private LanguageRepository $languages,
        private TranslatorInterface $translator,
    ) {}

    public function overview(ServerRequestInterface $request): ResponseInterface
    {
        return $this->page->render($request, 'admin/terms/overview.html.twig', [
            'page_title' => 'terms.title',
            'taxonomies' => $this->taxonomies->all(),
            'languages' => $this->languages->all(),
            'locale' => $this->page->locale($request),
        ]);
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $taxonomy = $this->taxonomy($request);
        $language = $this->language($this->page->query($request, 'language'));
        $translationOf = $this->page->query($request, 'translation_of');
        $source = $translationOf === '' ? null : $this->taxonomies->findTerm($translationOf);

        return $this->listPage($request, $taxonomy, $language, ['name' => $source === null ? '' : $source->name, 'slug' => '', 'parent' => '', 'description' => '', 'sort' => '0', 'translation_of' => $source === null ? '' : $source->uuid]);
    }

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        $taxonomy = $this->taxonomy($request);
        $language = $this->language($this->page->input($request, 'language'));
        $values = $this->values($request) + ['translation_of' => $this->page->input($request, 'translation_of')];
        try {
            $term = $this->terms->create($taxonomy->key, $language, $values, $values['translation_of'] === '' ? null : $values['translation_of']);
        } catch (ValidationException $e) {
            return $this->listPage($request, $taxonomy, $language, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'terms.created', ['name' => $term->name]);

        return $this->page->redirect($request, '/admin/taxonomies/' . $taxonomy->key . '?language=' . rawurlencode($language));
    }

    public function edit(ServerRequestInterface $request): ResponseInterface
    {
        $term = $this->term($request);

        return $this->form($request, $term, ['name' => $term->name, 'slug' => $term->slug, 'parent' => $term->parentUuid ?? '', 'description' => $term->description, 'sort' => (string) $term->sort]);
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $term = $this->term($request);
        $values = $this->values($request);
        try {
            $term = $this->terms->update($term->uuid, $values);
        } catch (ValidationException $e) {
            return $this->form($request, $term, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'terms.saved', ['name' => $term->name]);

        return $this->page->redirect($request, '/admin/terms/' . $term->uuid);
    }

    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        $term = $this->term($request);
        $taxonomy = $this->taxonomyOf($term);
        $this->terms->delete($term->uuid);
        $this->page->flash($request, 'success', 'terms.deleted', ['name' => $term->name]);

        return $this->page->redirect($request, '/admin/taxonomies/' . $taxonomy->key . '?language=' . rawurlencode($term->language));
    }

    /**
     * @return array<string, string>
     */
    private function values(ServerRequestInterface $request): array
    {
        $values = [];
        foreach (['name', 'slug', 'parent', 'description', 'sort'] as $key) {
            $values[$key] = $this->page->input($request, $key);
        }

        return $values;
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private function listPage(ServerRequestInterface $request, Taxonomy $taxonomy, string $language, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $terms = $this->taxonomies->terms($taxonomy->id, $language);
        $name = $taxonomy->name($locale);

        return $this->page->render($request, 'admin/terms/index.html.twig', [
            'heading' => $name,
            'taxonomy' => $taxonomy,
            'language' => $this->languages->find($language),
            'languages' => $this->languages->all(),
            'terms' => $terms,
            'parents' => $this->parentOptions($terms, null),
            'values' => $values,
            'errors' => $errors,
            'breadcrumbs' => [
                ['label' => $this->translator->translate('terms.title', [], $locale), 'path' => '/admin/taxonomies'],
                ['label' => $name, 'path' => ''],
            ],
        ], $status);
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private function form(ServerRequestInterface $request, Term $term, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $taxonomy = $this->taxonomyOf($term);
        $translations = [];
        $existing = $this->taxonomies->termTranslations($term->translationGroup);
        foreach ($this->languages->all() as $code => $language) {
            if ($code !== $term->language && ($language->isEnabled || isset($existing[$code]))) {
                $translations[] = ['language' => $language, 'term' => $existing[$code] ?? null];
            }
        }
        $heading = $this->translator->translate('terms.edit', ['name' => $term->name], $locale);

        return $this->page->render($request, 'admin/terms/form.html.twig', [
            'heading' => $heading,
            'taxonomy' => $taxonomy,
            'term' => $term,
            'language' => $this->languages->find($term->language),
            'parents' => $this->parentOptions($this->taxonomies->terms($taxonomy->id, $term->language), $term),
            'translations' => $translations,
            'values' => $values,
            'errors' => $errors,
            'breadcrumbs' => [
                ['label' => $this->translator->translate('terms.title', [], $locale), 'path' => '/admin/taxonomies'],
                ['label' => $taxonomy->name($locale), 'path' => '/admin/taxonomies/' . $taxonomy->key . '?language=' . rawurlencode($term->language)],
                ['label' => $term->name, 'path' => ''],
            ],
        ], $status);
    }

    /**
     * Terms that may be the parent: none for a flat taxonomy; never the term itself or its descendants.
     *
     * @param list<Term> $terms tree-ordered
     *
     * @return list<array{value: string, label: string}>
     */
    private function parentOptions(array $terms, ?Term $self): array
    {
        $options = [];
        $skipDepth = null;
        foreach ($terms as $term) {
            if ($skipDepth !== null && $term->depth > $skipDepth) {
                continue;
            }
            $skipDepth = null;
            if ($self !== null && $term->id === $self->id) {
                $skipDepth = $term->depth;

                continue;
            }
            $options[] = ['value' => $term->uuid, 'label' => str_repeat('— ', $term->depth) . $term->name];
        }

        return $options;
    }

    private function taxonomy(ServerRequestInterface $request): Taxonomy
    {
        return $this->taxonomies->find($this->page->parameter($request, 'key')) ?? throw new NotFoundHttpException();
    }

    private function term(ServerRequestInterface $request): Term
    {
        return $this->taxonomies->findTerm($this->page->parameter($request, 'uuid')) ?? throw new NotFoundHttpException();
    }

    private function taxonomyOf(Term $term): Taxonomy
    {
        foreach ($this->taxonomies->all() as $taxonomy) {
            if ($taxonomy->id === $term->taxonomyId) {
                return $taxonomy;
            }
        }

        throw new NotFoundHttpException();
    }

    private function language(string $code): string
    {
        return $this->languages->find($code) !== null ? $code : ($this->languages->default()->code ?? 'en');
    }
}
