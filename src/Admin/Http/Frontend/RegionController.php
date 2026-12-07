<?php

declare(strict_types=1);

namespace Cms\Admin\Http\Frontend;

use Cms\Admin\Content\EditorOperation;
use Cms\Admin\Content\EditorView;
use Cms\Admin\Content\FormValues;
use Cms\Admin\Http\AdminPage;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Exception\NotFoundHttpException;
use Cms\I18n\Language;
use Cms\I18n\LanguageRepository;
use Cms\Menus\MenuItem;
use Cms\Menus\RegionService;
use Cms\Theme\ThemeChain;
use Cms\Theme\ThemeManifest;
use Cms\Theme\ThemeRegistry;
use Cms\View\PageRenderer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Blocks in the active theme's regions, per language (`widgets.manage`,
 * ADR-027). It reuses the content editor's server-side block editor; each
 * top-level block also carries an audience.
 */
final readonly class RegionController
{
    public function __construct(
        private AdminPage $page,
        private RegionService $regions,
        private ThemeRegistry $themes,
        private LanguageRepository $languages,
        private EditorView $editor,
        private EditorOperation $operations,
        private FormValues $formValues,
        private PageRenderer $pages,
        private TranslatorInterface $translator,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $chain = $this->themes->active();
        $languages = $this->languages->enabled();
        $regions = [];
        foreach ($chain?->regions() ?? [] as $key => $labels) {
            $counts = [];
            foreach ($languages as $language) {
                $counts[] = ['language' => $language, 'count' => count($this->regions->blocks($chain->slug(), $key, $language->code))];
            }
            $regions[] = ['key' => $key, 'label' => ThemeManifest::label($labels, $locale, $key), 'counts' => $counts];
        }

        return $this->page->render($request, 'admin/regions/index.html.twig', [
            'page_title' => 'widgets.title',
            'theme_name' => $chain?->theme()->name($locale),
            'regions' => $regions,
        ]);
    }

    public function edit(ServerRequestInterface $request): ResponseInterface
    {
        [$chain, $region, $label] = $this->region($request);
        $language = $this->language($this->page->query($request, 'language'));
        $blocks = [];
        $timezone = $this->timezone($request);
        foreach ($this->regions->blocks($chain->slug(), $region, $language->code) as $entry) {
            $form = $this->formValues->blocks([$entry['block']], $timezone)[0] ?? null;
            if ($form !== null) {
                $blocks[] = $form + ['audience' => $entry['audience']];
            }
        }

        return $this->editPage($request, $chain, $region, $label, $language, $blocks);
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        [$chain, $region, $label] = $this->region($request);
        $language = $this->language($this->page->input($request, 'language'));
        $body = $request->getParsedBody();
        $blocks = is_array($body) && is_array($body['blocks'] ?? null) ? array_values($body['blocks']) : [];
        $op = $this->page->input($request, 'op');
        if (EditorOperation::isEditorOp($op)) {
            $addTypes = is_array($body) && is_array($body['add_type'] ?? null) ? $body['add_type'] : [];
            $result = $this->operations->apply($op, $blocks, [], $addTypes);

            return $this->editPage($request, $chain, $region, $label, $language, $result['blocks'], [], 200, $result['focus'], true);
        }
        $audiences = [];
        $plain = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $audiences[] = is_string($block['audience'] ?? null) ? $block['audience'] : 'all';
            unset($block['audience']);
            $plain[] = $block;
        }
        try {
            $this->regions->save($chain->slug(), $region, $language->code, $plain, $audiences, $this->timezone($request));
        } catch (ValidationException $e) {
            return $this->editPage($request, $chain, $region, $label, $language, $blocks, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'widgets.saved', ['region' => $label]);

        return $this->page->redirect($request, '/admin/widgets/' . $region . '?language=' . rawurlencode($language->code));
    }

    /**
     * @param list<mixed> $blocks form-shaped blocks, each with an audience
     * @param array<string, string> $errors
     */
    private function editPage(ServerRequestInterface $request, ThemeChain $chain, string $region, string $label, Language $language, array $blocks, array $errors = [], int $status = 200, string $focus = '', bool $unsaved = false): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $view = $this->editor->blocks($blocks, $errors, $locale);
        $audienceOptions = array_map(fn(string $audience): array => [
            'value' => $audience,
            'label' => $this->translator->translate('menus.items.audience.' . $audience, [], $locale),
        ], MenuItem::AUDIENCES);
        foreach ($view['blocks'] as $index => $block) {
            $stored = is_string($block['path'] ?? null) && ctype_digit($block['path']) ? ($blocks[(int) $block['path']] ?? null) : null;
            $audience = is_array($stored) && is_string($stored['audience'] ?? null) && in_array($stored['audience'], MenuItem::AUDIENCES, true) ? $stored['audience'] : 'all';
            $view['blocks'][$index]['audience'] = ['value' => $audience, 'options' => $audienceOptions];
        }
        $summary = $this->editor->summary($errors, $view['blocks'], $locale);
        if (isset($errors['blocks'])) {
            $summary[] = ['id' => 'blocks-heading', 'label' => $this->translator->translate('widgets.blocks', [], $locale), 'error' => $errors['blocks']];
            $summary = array_values(array_filter($summary, static fn(array $entry): bool => $entry['id'] !== EditorView::id('blocks')));
        }
        $tabs = [];
        foreach ($this->languages->enabled() as $enabled) {
            $tabs[] = ['language' => $enabled, 'current' => $enabled->code === $language->code];
        }
        $heading = $this->translator->translate('widgets.edit', ['region' => $label], $locale);

        return $this->page->render($request, 'admin/regions/edit.html.twig', [
            'heading' => $heading,
            'region' => $region,
            'language' => $language,
            'tabs' => $tabs,
            'blocks' => $view,
            'errors' => $errors,
            'summary' => $summary,
            'focus' => $focus,
            'unsaved' => $unsaved,
            'theme_name' => $chain->theme()->name($locale),
            'breadcrumbs' => [
                ['label' => $this->translator->translate('widgets.title', [], $locale), 'path' => '/admin/widgets'],
                ['label' => $label, 'path' => ''],
            ],
        ], $status);
    }

    /**
     * @return array{0: ThemeChain, 1: string, 2: string}
     */
    private function region(ServerRequestInterface $request): array
    {
        $chain = $this->themes->active() ?? throw new NotFoundHttpException();
        $region = $this->page->parameter($request, 'region');
        $labels = $chain->regions()[$region] ?? throw new NotFoundHttpException();

        return [$chain, $region, ThemeManifest::label($labels, $this->page->locale($request), $region)];
    }

    private function language(string $code): Language
    {
        if ($code === '') {
            return $this->languages->default() ?? $this->languages->enabled()[0] ?? throw new NotFoundHttpException();
        }
        $language = $this->languages->find($code);
        if ($language === null || !$language->isEnabled) {
            throw new NotFoundHttpException();
        }

        return $language;
    }

    private function timezone(ServerRequestInterface $request): \DateTimeZone
    {
        try {
            return new \DateTimeZone($this->pages->timezone($request));
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    }
}
