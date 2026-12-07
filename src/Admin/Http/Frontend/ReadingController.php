<?php

declare(strict_types=1);

namespace Cms\Admin\Http\Frontend;

use Cms\Admin\Http\AdminPage;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\I18n\LanguageRepository;
use Cms\Routing\ReadingSettingsService;
use Cms\Routing\RoutingSettings;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Reading settings: front page, items per page, default-language prefix.
 */
final readonly class ReadingController
{
    private const int CANDIDATES = 300;

    public function __construct(
        private AdminPage $page,
        private ReadingSettingsService $reading,
        private ContentItemRepository $items,
        private ContentTypeRepository $types,
        private LanguageRepository $languages,
        private TranslatorInterface $translator,
    ) {}

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $current = $this->reading->current();

        return $this->form($request, [
            'front_page' => $current['front_page'],
            'per_page' => (string) $current['per_page'],
            'prefix_default_language' => $current['prefix_default_language'] ? '1' : '',
        ]);
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $values = [
            'front_page' => $this->page->input($request, 'front_page'),
            'per_page' => $this->page->input($request, 'per_page'),
            'prefix_default_language' => $this->page->input($request, 'prefix_default_language') === '1' ? '1' : '',
        ];
        try {
            $this->reading->save($values['front_page'], $values['per_page'], $values['prefix_default_language'] === '1');
        } catch (ValidationException $e) {
            return $this->form($request, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'reading.saved');

        return $this->page->redirect($request, '/admin/settings/reading');
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private function form(ServerRequestInterface $request, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $default = $this->languages->default();
        $typeNames = [];
        foreach ($this->types->all() as $type) {
            if ($type->isRoutable) {
                $typeNames[$type->id] = $type->name($locale);
            }
        }
        $options = [['value' => '', 'label' => $this->translator->translate('reading.front_page.latest', [], $locale)]];
        $seen = [];
        $candidates = $this->items->candidates(array_keys($typeNames), $default?->code, null, self::CANDIDATES);
        if ($values['front_page'] !== '' && $this->reading->isFrontPageCandidate($values['front_page'])) {
            $translations = $this->items->translations($values['front_page']);
            $current = $translations[$default->code ?? ''] ?? reset($translations);
            if ($current !== false) {
                array_unshift($candidates, $current);
            }
        }
        foreach ($candidates as $item) {
            if (isset($seen[$item->translationGroup]) || $item->isTrashed()) {
                continue;
            }
            $seen[$item->translationGroup] = true;
            $options[] = ['value' => $item->translationGroup, 'label' => $item->title . ' (' . ($typeNames[$item->typeId] ?? $item->typeKey) . ')', 'lang' => $item->language];
        }

        return $this->page->render($request, 'admin/settings/reading.html.twig', [
            'page_title' => 'reading.title',
            'values' => $values,
            'errors' => $errors,
            'front_page_options' => $options,
            'max_per_page' => RoutingSettings::MAX_PER_PAGE,
            'default_language' => $default,
        ], $status);
    }
}
