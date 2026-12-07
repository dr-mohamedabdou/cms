<?php

declare(strict_types=1);

namespace Cms\Admin\Http\Frontend;

use Cms\Admin\Http\AdminPage;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Exception\NotFoundHttpException;
use Cms\I18n\Language;
use Cms\I18n\LanguageRepository;
use Cms\Menus\Menu;
use Cms\Menus\MenuItem;
use Cms\Menus\MenuRepository;
use Cms\Menus\MenuService;
use Cms\Theme\ThemeManifest;
use Cms\Theme\ThemeRegistry;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Menus, their items and their theme locations (`menus.manage`, ADR-027).
 * Every action is a plain form, so the screen works without script.
 */
final readonly class MenuController
{
    private const int TARGET_LIMIT = 300;
    private const array ITEM_FIELDS = ['type', 'target_content', 'target_term', 'target_archive', 'url', 'label', 'parent', 'audience', 'new_tab'];

    public function __construct(
        private AdminPage $page,
        private MenuService $service,
        private MenuRepository $menus,
        private ThemeRegistry $themes,
        private LanguageRepository $languages,
        private ContentItemRepository $items,
        private ContentTypeRepository $types,
        private TaxonomyRepository $taxonomies,
        private TranslatorInterface $translator,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        return $this->indexPage($request, $this->language($this->page->query($request, 'language')), ['key' => '', 'name' => '']);
    }

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        $language = $this->language($this->page->input($request, 'language'));
        $values = ['key' => $this->page->input($request, 'key'), 'name' => $this->page->input($request, 'name')];
        try {
            $menu = $this->service->create($language->code, $values);
        } catch (ValidationException $e) {
            return $this->indexPage($request, $language, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'menus.created', ['name' => $menu->name]);

        return $this->page->redirect($request, '/admin/menus/' . $menu->uuid);
    }

    public function locations(ServerRequestInterface $request): ResponseInterface
    {
        $language = $this->language($this->page->input($request, 'language'));
        $chain = $this->themes->active() ?? throw new NotFoundHttpException();
        $chosen = $this->page->inputMap($request, 'locations');
        try {
            foreach (array_keys($chain->menuLocations()) as $location) {
                $this->service->assign($chain->slug(), $location, $language->code, $chosen[$location] ?? '');
            }
        } catch (ValidationException $e) {
            return $this->indexPage($request, $language, ['key' => '', 'name' => ''], $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'menus.locations.saved');

        return $this->page->redirect($request, '/admin/menus?language=' . rawurlencode($language->code));
    }

    public function edit(ServerRequestInterface $request): ResponseInterface
    {
        $menu = $this->menu($request);

        return $this->editPage($request, $menu, ['name' => $menu->name], $this->blankItem());
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $menu = $this->menu($request);
        $values = ['name' => $this->page->input($request, 'name')];
        try {
            $menu = $this->service->rename($menu->uuid, $values);
        } catch (ValidationException $e) {
            return $this->editPage($request, $menu, $values, $this->blankItem(), $e->errors, [], 422);
        }
        $this->page->flash($request, 'success', 'menus.saved', ['name' => $menu->name]);

        return $this->page->redirect($request, '/admin/menus/' . $menu->uuid);
    }

    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        $menu = $this->menu($request);
        $this->service->delete($menu->uuid);
        $this->page->flash($request, 'success', 'menus.deleted', ['name' => $menu->name]);

        return $this->page->redirect($request, '/admin/menus?language=' . rawurlencode($menu->language));
    }

    public function translate(ServerRequestInterface $request): ResponseInterface
    {
        $menu = $this->menu($request);
        $language = $this->language($this->page->input($request, 'language'));
        try {
            $translation = $this->service->create($language->code, ['name' => $menu->name], $menu->uuid);
        } catch (ValidationException $e) {
            foreach ($e->errors as $error) {
                $this->page->flash($request, 'danger', $error);
            }

            return $this->page->redirect($request, '/admin/menus/' . $menu->uuid);
        }
        $this->page->flash($request, 'success', 'menus.translated', ['language' => $language->nativeName]);

        return $this->page->redirect($request, '/admin/menus/' . $translation->uuid);
    }

    public function addItem(ServerRequestInterface $request): ResponseInterface
    {
        $menu = $this->menu($request);
        $values = $this->itemValues($request);
        try {
            $item = $this->service->addItem($menu->uuid, $this->serviceInput($values));
        } catch (ValidationException $e) {
            return $this->editPage($request, $menu, ['name' => $menu->name], $values, [], $this->itemErrors($e->errors, $values['type']), 422);
        }
        $this->page->flash($request, 'success', 'menus.items.added');

        return $this->page->redirect($request, '/admin/menus/' . $menu->uuid . '#item-' . $item->uuid);
    }

    public function editItem(ServerRequestInterface $request): ResponseInterface
    {
        [$menu, $item] = $this->item($request);

        return $this->itemPage($request, $menu, $item, $this->formValues($item));
    }

    public function updateItem(ServerRequestInterface $request): ResponseInterface
    {
        [$menu, $item] = $this->item($request);
        $values = ['type' => $item->type] + $this->itemValues($request);
        try {
            $this->service->updateItem($item->uuid, $this->serviceInput($values));
        } catch (ValidationException $e) {
            return $this->itemPage($request, $menu, $item, $values, $this->itemErrors($e->errors, $values['type']), 422);
        }
        $this->page->flash($request, 'success', 'menus.items.saved');

        return $this->page->redirect($request, '/admin/menus/' . $menu->uuid . '#item-' . $item->uuid);
    }

    public function deleteItem(ServerRequestInterface $request): ResponseInterface
    {
        [$menu, $item] = $this->item($request);
        $this->service->deleteItem($item->uuid);
        $this->page->flash($request, 'success', 'menus.items.deleted');

        return $this->page->redirect($request, '/admin/menus/' . $menu->uuid);
    }

    public function moveItem(ServerRequestInterface $request): ResponseInterface
    {
        [$menu, $item] = $this->item($request);
        try {
            $this->service->move($item->uuid, $this->page->input($request, 'direction'));
        } catch (ValidationException $e) {
            foreach ($e->errors as $error) {
                $this->page->flash($request, 'danger', $error);
            }
        }

        return $this->page->redirect($request, '/admin/menus/' . $menu->uuid . '#item-' . $item->uuid);
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private function indexPage(ServerRequestInterface $request, Language $language, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $menus = $this->menus->all($language->code);
        $chain = $this->themes->active();
        $locations = [];
        if ($chain !== null) {
            $assigned = $this->menus->assignments($chain->slug(), $language->code);
            foreach ($chain->menuLocations() as $location => $labels) {
                $current = isset($assigned[$location]) ? $this->menus->findById($assigned[$location]) : null;
                $locations[] = ['key' => $location, 'label' => ThemeManifest::label($labels, $locale, $location), 'value' => $current->uuid ?? ''];
            }
        }
        $options = [['value' => '', 'label' => $this->t($request, 'menus.locations.none')]];
        foreach ($menus as $menu) {
            $options[] = ['value' => $menu->uuid, 'label' => $menu->name];
        }

        return $this->page->render($request, 'admin/menus/index.html.twig', [
            'page_title' => 'menus.title',
            'language' => $language,
            'languages' => $this->languages->enabled(),
            'menus' => $menus,
            'theme_name' => $chain === null ? null : $chain->theme()->name($locale),
            'locations' => $locations,
            'menu_options' => $options,
            'values' => $values,
            'errors' => $errors,
        ], $status);
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $item
     * @param array<string, string> $errors
     * @param array<string, string> $itemErrors
     */
    private function editPage(ServerRequestInterface $request, Menu $menu, array $values, array $item, array $errors = [], array $itemErrors = [], int $status = 200): ResponseInterface
    {
        $items = $this->menus->items($menu->id);
        $byId = [];
        foreach ($items as $entry) {
            $byId[$entry->id] = $entry;
        }
        $rows = [];
        $parents = [['value' => '', 'label' => $this->t($request, 'menus.items.top')]];
        foreach ($items as $entry) {
            $depth = $this->depth($entry, $byId);
            $label = $this->displayLabel($request, $entry);
            $siblings = array_values(array_filter($items, static fn(MenuItem $s): bool => $s->parentId === $entry->parentId));
            $position = array_search($entry, $siblings, true);
            $rows[] = [
                'item' => $entry,
                'label' => $label,
                'depth' => $depth,
                'detail' => $this->detail($request, $entry),
                'can_up' => $position !== false && $position > 0,
                'can_down' => $position !== false && $position < count($siblings) - 1,
                'can_in' => $position !== false && $position > 0,
                'can_out' => $entry->parentId !== null,
            ];
            if ($depth < MenuService::MAX_DEPTH) {
                $parents[] = ['value' => $entry->uuid, 'label' => str_repeat('— ', $depth - 1) . $label];
            }
        }
        $translations = [];
        $existing = $this->menus->translations($menu->translationGroup);
        foreach ($this->languages->enabled() as $language) {
            $translations[] = ['language' => $language, 'menu' => $existing[$language->code] ?? null];
        }

        return $this->page->render($request, 'admin/menus/edit.html.twig', [
            'heading' => $this->t($request, 'menus.edit', ['name' => $menu->name]),
            'menu' => $menu,
            'language' => $this->languages->find($menu->language),
            'rows' => $rows,
            'values' => $values,
            'item' => $item,
            'errors' => $errors,
            'item_errors' => $itemErrors,
            'parents' => $parents,
            'translations' => $translations,
            'choices' => $this->choices($request, $menu->language, $item),
            'breadcrumbs' => [
                ['label' => $this->t($request, 'menus.title'), 'path' => '/admin/menus?language=' . rawurlencode($menu->language)],
                ['label' => $menu->name, 'path' => ''],
            ],
        ], $status);
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private function itemPage(ServerRequestInterface $request, Menu $menu, MenuItem $item, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        $label = $this->displayLabel($request, $item);

        return $this->page->render($request, 'admin/menus/item.html.twig', [
            'heading' => $this->t($request, 'menus.items.edit', ['label' => $label]),
            'menu' => $menu,
            'entry' => $item,
            'item' => $values,
            'item_errors' => $errors,
            'choices' => $this->choices($request, $menu->language, $values),
            'breadcrumbs' => [
                ['label' => $this->t($request, 'menus.title'), 'path' => '/admin/menus?language=' . rawurlencode($menu->language)],
                ['label' => $menu->name, 'path' => '/admin/menus/' . $menu->uuid],
                ['label' => $label, 'path' => ''],
            ],
        ], $status);
    }

    /**
     * Options for the item form: routable content, terms and archives in the menu's language.
     *
     * @param array<string, string> $values
     *
     * @return array<string, list<array{value: string, label: string}>>
     */
    private function choices(ServerRequestInterface $request, string $language, array $values): array
    {
        $locale = $this->page->locale($request);
        $routable = array_values(array_filter($this->types->all(), static fn($type): bool => $type->isRoutable));
        $content = [];
        $include = ($values['target_content'] ?? '') !== '' ? [$values['target_content']] : [];
        $typeNames = [];
        foreach ($routable as $type) {
            $typeNames[$type->id] = $type->name($locale);
        }
        foreach ($this->items->candidates(array_keys($typeNames), $language, null, self::TARGET_LIMIT, $include) as $candidate) {
            if (!$candidate->isTrashed()) {
                $content[] = ['value' => $candidate->uuid, 'label' => $candidate->title . ' (' . ($typeNames[$candidate->typeId] ?? $candidate->typeKey) . ')'];
            }
        }
        $terms = [];
        foreach ($this->taxonomies->all() as $taxonomy) {
            foreach (array_slice($this->taxonomies->terms($taxonomy->id, $language), 0, self::TARGET_LIMIT) as $term) {
                $terms[] = ['value' => $term->uuid, 'label' => str_repeat('— ', $term->depth) . $term->name . ' (' . $taxonomy->name($locale) . ')'];
            }
        }
        $archives = [];
        foreach ($routable as $type) {
            if ($type->hasArchive) {
                $archives[] = ['value' => $type->key, 'label' => $type->plural($locale)];
            }
        }
        $choose = [['value' => '', 'label' => $this->t($request, 'menus.items.choose')]];

        return [
            'content' => [...$choose, ...$content],
            'term' => [...$choose, ...$terms],
            'archive' => [...$choose, ...$archives],
            'type' => array_map(fn(string $type): array => ['value' => $type, 'label' => $this->t($request, 'menus.items.type.' . $type)], MenuItem::TYPES),
            'audience' => array_map(fn(string $audience): array => ['value' => $audience, 'label' => $this->t($request, 'menus.items.audience.' . $audience)], MenuItem::AUDIENCES),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function itemValues(ServerRequestInterface $request): array
    {
        $values = [];
        foreach (self::ITEM_FIELDS as $field) {
            $values[$field] = $this->page->input($request, $field);
        }

        return $values;
    }

    /**
     * @return array<string, string>
     */
    private function blankItem(): array
    {
        return array_fill_keys(self::ITEM_FIELDS, '') + ['type' => 'content', 'audience' => 'all'];
    }

    /**
     * @return array<string, string>
     */
    private function formValues(MenuItem $item): array
    {
        return [
            'type' => $item->type,
            'target_content' => $item->type === 'content' ? (string) $item->target : '',
            'target_term' => $item->type === 'term' ? (string) $item->target : '',
            'target_archive' => $item->type === 'archive' ? (string) $item->target : '',
            'url' => (string) $item->url,
            'label' => (string) $item->label,
            'parent' => '',
            'audience' => $item->audience,
            'new_tab' => $item->newTab ? '1' : '',
        ];
    }

    /**
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    private function serviceInput(array $values): array
    {
        $type = $values['type'] ?? '';

        return [
            'type' => $type,
            'target' => match ($type) {
                'content' => $values['target_content'] ?? '',
                'term' => $values['target_term'] ?? '',
                'archive' => $values['target_archive'] ?? '',
                default => '',
            },
            'url' => $values['url'] ?? '',
            'label' => $values['label'] ?? '',
            'parent' => $values['parent'] ?? '',
            'audience' => $values['audience'] ?? 'all',
            'new_tab' => $values['new_tab'] ?? '',
        ];
    }

    /**
     * Maps the service's `target` error to the field shown for the item's type.
     *
     * @param array<string, string> $errors
     *
     * @return array<string, string>
     */
    private function itemErrors(array $errors, string $type): array
    {
        $mapped = [];
        foreach ($errors as $field => $error) {
            $mapped[$field === 'target' && in_array($type, ['content', 'term', 'archive'], true) ? 'target_' . $type : $field] = $error;
        }

        return $mapped;
    }

    private function displayLabel(ServerRequestInterface $request, MenuItem $item): string
    {
        if ($item->label !== null && $item->label !== '') {
            return $item->label;
        }

        return match ($item->type) {
            'content' => ($item->target === null ? null : $this->items->findByUuid($item->target)?->title) ?? $this->t($request, 'menus.items.missing'),
            'term' => ($item->target === null ? null : $this->taxonomies->findTerm($item->target)?->name) ?? $this->t($request, 'menus.items.missing'),
            'archive' => ($item->target === null ? null : $this->types->find($item->target)?->plural($this->page->locale($request))) ?? $this->t($request, 'menus.items.missing'),
            default => '—',
        };
    }

    private function detail(ServerRequestInterface $request, MenuItem $item): string
    {
        $type = $this->t($request, 'menus.items.type.' . $item->type);
        if ($item->type === 'url' && $item->url !== null) {
            return $type . ': ' . $item->url;
        }
        if ($item->type === 'content' && $item->target !== null) {
            $content = $this->items->findByUuid($item->target);
            if ($content === null || $content->isTrashed()) {
                return $type . ' · ' . $this->t($request, 'menus.items.missing');
            }
            if ($content->status !== 'published') {
                return $type . ' · ' . $this->t($request, 'menus.items.not_live');
            }
        }

        return $type;
    }

    /**
     * @param array<int, MenuItem> $byId
     */
    private function depth(MenuItem $item, array $byId): int
    {
        $depth = 1;
        while ($item->parentId !== null && isset($byId[$item->parentId]) && $depth < 10) {
            $item = $byId[$item->parentId];
            $depth++;
        }

        return $depth;
    }

    private function menu(ServerRequestInterface $request): Menu
    {
        return $this->menus->find($this->page->parameter($request, 'uuid')) ?? throw new NotFoundHttpException();
    }

    /**
     * @return array{0: Menu, 1: MenuItem}
     */
    private function item(ServerRequestInterface $request): array
    {
        $item = $this->menus->findItem($this->page->parameter($request, 'uuid')) ?? throw new NotFoundHttpException();
        $menu = $this->menus->findById($item->menuId) ?? throw new NotFoundHttpException();

        return [$menu, $item];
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

    /**
     * @param array<string, string|int> $parameters
     */
    private function t(ServerRequestInterface $request, string $key, array $parameters = []): string
    {
        return $this->translator->translate($key, $parameters, $this->page->locale($request));
    }
}
