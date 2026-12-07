<?php

declare(strict_types=1);

namespace Cms\Menus;

use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Json;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Cms\Foundation\Uid\IdGenerator;
use Cms\I18n\LanguageRepository;
use Cms\Theme\FrontendChanged;
use Cms\Theme\ThemeRegistry;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Menus per language, their items and their theme locations (`menus.manage`,
 * ADR-027). Items nest up to three levels.
 *
 * Item input keys: type (content, term, archive, url, label), target (a
 * content or term UUID, or a content type key), url, label, new_tab,
 * audience (all, guests, signed_in), parent (item UUID or '').
 */
final readonly class MenuService
{
    public const int MAX_DEPTH = 3;
    public const int MAX_ITEMS = 200;
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    public function __construct(
        private MenuRepository $menus,
        private ContentItemRepository $items,
        private ContentTypeRepository $types,
        private TaxonomyRepository $taxonomies,
        private LanguageRepository $languages,
        private ThemeRegistry $themes,
        private AuthorizerInterface $authorizer,
        private AuditLoggerInterface $audit,
        private Connection $db,
        private IdGenerator $ids,
        private ClockInterface $clock,
        private EventDispatcherInterface $events,
    ) {}

    /**
     * @param array<string, mixed> $input key, name
     *
     * @throws ValidationException
     */
    public function create(string $language, array $input, ?string $translationOf = null): Menu
    {
        $this->authorizer->authorize(MenuPermissions::MANAGE);
        $errors = [];
        if ($this->languages->find($language) === null) {
            $errors['language'] = 'validation.invalid';
        }
        $source = null;
        if ($translationOf !== null) {
            $source = $this->menus->find($translationOf) ?? throw ValidationException::single('menu', 'validation.menu.missing');
            $key = $source->key;
        } else {
            $key = is_string($input['key'] ?? null) ? strtolower(trim($input['key'])) : '';
            if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $key) !== 1) {
                $errors['key'] = 'validation.menu.key';
            }
        }
        if (!isset($errors['key']) && $this->menus->keyTaken($key, $language, null)) {
            $errors[$source === null ? 'key' : 'language'] = 'validation.menu.key_taken';
        }
        $name = $this->name($input['name'] ?? ($source->name ?? null), $errors);
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $now = $this->clock->now();
        $menu = $this->db->transaction(function () use ($key, $language, $name, $source, $now): Menu {
            $id = $this->menus->insert([
                'uuid' => $this->ids->uuidBytes(),
                'key' => $key,
                'language_code' => $language,
                'translation_group_uuid' => $source === null ? $this->ids->uuidBytes() : IdGenerator::uuidToBytes($source->translationGroup),
                'name' => $name,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if ($source !== null) {
                $this->copyItems($source, $id, $language);
            }

            return $this->menus->findById($id) ?? throw new \LogicException('The menu was not stored.');
        });
        $this->audit->record('menu.created', 'menu', $menu->uuid, ['key' => $key, 'language' => $language]);
        $this->changed();

        return $menu;
    }

    /**
     * @param array<string, mixed> $input name
     *
     * @throws ValidationException
     */
    public function rename(string $uuid, array $input): Menu
    {
        $this->authorizer->authorize(MenuPermissions::MANAGE);
        $menu = $this->require($uuid);
        $errors = [];
        $name = $this->name($input['name'] ?? null, $errors);
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $this->menus->update($menu->id, ['name' => $name, 'updated_at' => $this->clock->now()]);
        $this->audit->record('menu.updated', 'menu', $menu->uuid, ['name' => $name]);
        $this->changed();

        return $this->require($uuid);
    }

    public function delete(string $uuid): void
    {
        $this->authorizer->authorize(MenuPermissions::MANAGE);
        $menu = $this->require($uuid);
        $this->menus->delete($menu->id);
        $this->audit->record('menu.deleted', 'menu', $menu->uuid, ['key' => $menu->key, 'language' => $menu->language]);
        $this->changed();
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws ValidationException
     */
    public function addItem(string $menuUuid, array $input): MenuItem
    {
        $this->authorizer->authorize(MenuPermissions::MANAGE);
        $menu = $this->require($menuUuid);
        if (count($this->menus->items($menu->id)) >= self::MAX_ITEMS) {
            throw ValidationException::single('menu', 'validation.menu.too_many');
        }
        $values = $this->itemValues($menu, $input, null);
        $values['sort'] = count($this->menus->siblings($menu->id, $values['parent_id'])) + 1;
        $id = $this->menus->insertItem($values + ['uuid' => $this->ids->uuidBytes(), 'menu_id' => $menu->id]);
        $item = $this->menus->findItemById($id) ?? throw new \LogicException('The menu item was not stored.');
        $this->touch($menu);
        $this->audit->record('menu.item_added', 'menu', $menu->uuid, ['item' => $item->uuid, 'type' => $item->type]);

        return $item;
    }

    /**
     * @param array<string, mixed> $input as for addItem(); parent is ignored (use move())
     *
     * @throws ValidationException
     */
    public function updateItem(string $itemUuid, array $input): MenuItem
    {
        $this->authorizer->authorize(MenuPermissions::MANAGE);
        $item = $this->requireItem($itemUuid);
        $menu = $this->menus->findById($item->menuId) ?? throw ValidationException::single('menu', 'validation.menu.missing');
        $values = $this->itemValues($menu, $input, $item);
        unset($values['parent_id']);
        $this->menus->updateItem($item->id, $values);
        $this->touch($menu);
        $this->audit->record('menu.item_updated', 'menu', $menu->uuid, ['item' => $item->uuid]);

        return $this->requireItem($itemUuid);
    }

    public function deleteItem(string $itemUuid): void
    {
        $this->authorizer->authorize(MenuPermissions::MANAGE);
        $item = $this->requireItem($itemUuid);
        $menu = $this->menus->findById($item->menuId) ?? throw ValidationException::single('menu', 'validation.menu.missing');
        $this->db->transaction(function () use ($item): void {
            $this->menus->deleteItem($item->id);
            $this->renumber($item->menuId, $item->parentId);
        });
        $this->touch($menu);
        $this->audit->record('menu.item_deleted', 'menu', $menu->uuid, ['item' => $item->uuid]);
    }

    /**
     * Moves an item: "up" or "down" among its siblings, "in" under the
     * sibling before it, or "out" to follow its parent.
     *
     * @throws ValidationException
     */
    public function move(string $itemUuid, string $direction): void
    {
        $this->authorizer->authorize(MenuPermissions::MANAGE);
        $item = $this->requireItem($itemUuid);
        $menu = $this->menus->findById($item->menuId) ?? throw ValidationException::single('menu', 'validation.menu.missing');
        $this->db->transaction(function () use ($item, $direction): void {
            $siblings = $this->menus->siblings($item->menuId, $item->parentId);
            $index = array_search($item->id, array_map(static fn(MenuItem $s): int => $s->id, $siblings), true);
            if ($index === false) {
                return;
            }
            switch ($direction) {
                case 'up':
                case 'down':
                    $swap = $direction === 'up' ? $index - 1 : $index + 1;
                    if (!isset($siblings[$swap])) {
                        return;
                    }
                    [$siblings[$index], $siblings[$swap]] = [$siblings[$swap], $siblings[$index]];
                    $this->store($siblings);
                    break;
                case 'in':
                    $parent = $siblings[$index - 1] ?? null;
                    if ($parent === null) {
                        return;
                    }
                    if ($this->menus->depth($parent->id) + 1 + $this->menus->height($item->id) > self::MAX_DEPTH) {
                        throw ValidationException::single('item', 'validation.menu.depth');
                    }
                    $this->menus->updateItem($item->id, ['parent_id' => $parent->id, 'sort' => count($this->menus->siblings($item->menuId, $parent->id)) + 1]);
                    $this->renumber($item->menuId, $item->parentId);
                    break;
                case 'out':
                    if ($item->parentId === null) {
                        return;
                    }
                    $parent = $this->menus->findItemById($item->parentId);
                    if ($parent === null) {
                        return;
                    }
                    $outer = $this->menus->siblings($item->menuId, $parent->parentId);
                    $position = array_search($parent->id, array_map(static fn(MenuItem $s): int => $s->id, $outer), true);
                    $this->menus->updateItem($item->id, ['parent_id' => $parent->parentId]);
                    $moved = $this->menus->findItemById($item->id) ?? $item;
                    $outer = array_values(array_filter($outer, static fn(MenuItem $s): bool => $s->id !== $item->id));
                    array_splice($outer, $position === false ? count($outer) : $position + 1, 0, [$moved]);
                    $this->store($outer);
                    $this->renumber($item->menuId, $item->parentId);
                    break;
                default:
                    throw ValidationException::single('direction', 'validation.invalid');
            }
        });
        $this->touch($menu);
        $this->audit->record('menu.item_moved', 'menu', $menu->uuid, ['item' => $item->uuid, 'direction' => $direction]);
    }

    /**
     * Shows a menu (or nothing, with null) at a theme location in a language.
     *
     * @throws ValidationException
     */
    public function assign(string $theme, string $location, string $language, ?string $menuUuid): void
    {
        $this->authorizer->authorize(MenuPermissions::MANAGE);
        $chain = $this->themes->chain($theme) ?? throw ValidationException::single('theme', 'validation.theme.invalid');
        if (!array_key_exists($location, $chain->menuLocations())) {
            throw ValidationException::single('location', 'validation.invalid');
        }
        $menuId = null;
        if ($menuUuid !== null && $menuUuid !== '') {
            $menu = $this->menus->find($menuUuid);
            if ($menu === null || $menu->language !== $language) {
                throw ValidationException::single('locations.' . $location, 'validation.menu.language');
            }
            $menuId = $menu->id;
        }
        $this->menus->assign($theme, $location, $language, $menuId);
        $this->audit->record('menu.assigned', 'theme', $theme, ['location' => $location, 'language' => $language, 'menu' => $menuUuid]);
        $this->changed();
    }

    public function require(string $uuid): Menu
    {
        return $this->menus->find($uuid) ?? throw ValidationException::single('menu', 'validation.menu.missing');
    }

    public function requireItem(string $uuid): MenuItem
    {
        return $this->menus->findItem($uuid) ?? throw ValidationException::single('item', 'validation.menu.missing');
    }

    /**
     * @param array<string, string> $errors
     */
    private function name(mixed $value, array &$errors): string
    {
        $name = is_string($value) ? trim($value) : '';
        if ($name === '') {
            $errors['name'] = 'validation.required';
        } elseif (mb_strlen($name) > 191 || preg_match('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $name) === 1) {
            $errors['name'] = 'validation.too_long';
        }

        return $name;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{parent_id: ?int, type: string, target: ?string, url: ?string, label: ?string, attributes: string, audience: string}
     *
     * @throws ValidationException
     */
    private function itemValues(Menu $menu, array $input, ?MenuItem $existing): array
    {
        $text = static fn(string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        $errors = [];
        $type = $existing->type ?? $text('type');
        if (!in_array($type, MenuItem::TYPES, true)) {
            throw ValidationException::single('type', 'validation.invalid');
        }
        $target = null;
        $url = null;
        switch ($type) {
            case 'content':
                $target = strtolower($text('target'));
                $item = preg_match(self::UUID, $target) === 1 ? $this->items->findByUuid($target) : null;
                $itemType = $item === null ? null : $this->types->findById($item->typeId);
                if ($item === null || $itemType === null || !$itemType->isRoutable || $item->language !== $menu->language || $item->isTrashed()) {
                    $errors['target'] = 'validation.menu.target';
                }
                break;
            case 'term':
                $target = strtolower($text('target'));
                $term = preg_match(self::UUID, $target) === 1 ? $this->taxonomies->findTerm($target) : null;
                if ($term === null || $term->language !== $menu->language) {
                    $errors['target'] = 'validation.menu.target';
                }
                break;
            case 'archive':
                $target = $text('target');
                $contentType = $this->types->find($target);
                if ($contentType === null || !$contentType->isRoutable || !$contentType->hasArchive) {
                    $errors['target'] = 'validation.menu.target';
                }
                break;
            case 'url':
                $url = $text('url');
                if (!self::validUrl($url)) {
                    $errors['url'] = 'validation.menu.url';
                }
                break;
        }
        $label = $text('label');
        if ($label === '' && in_array($type, ['url', 'label'], true)) {
            $errors['label'] = 'validation.required';
        } elseif (mb_strlen($label) > 255 || preg_match('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $label) === 1) {
            $errors['label'] = 'validation.too_long';
        }
        $audience = $text('audience') ?: 'all';
        if (!in_array($audience, MenuItem::AUDIENCES, true)) {
            $errors['audience'] = 'validation.invalid';
        }
        $parentId = null;
        if ($existing === null && $text('parent') !== '') {
            $parent = $this->menus->findItem(strtolower($text('parent')));
            if ($parent === null || $parent->menuId !== $menu->id) {
                $errors['parent'] = 'validation.invalid';
            } elseif ($this->menus->depth($parent->id) >= self::MAX_DEPTH) {
                $errors['parent'] = 'validation.menu.depth';
            } else {
                $parentId = $parent->id;
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $newTab = $input['new_tab'] ?? false;

        return [
            'parent_id' => $parentId,
            'type' => $type,
            'target' => $target === '' ? null : $target,
            'url' => $url,
            'label' => $label === '' ? null : $label,
            'attributes' => Json::encode(['new_tab' => $newTab === true || $newTab === '1' || $newTab === 'on']),
            'audience' => $audience,
        ];
    }

    /**
     * http and https URLs, mailto: and tel: links, and site paths ("/contact").
     */
    public static function validUrl(string $url): bool
    {
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\s\x00-\x1F\x7F]/', $url) === 1) {
            return false;
        }
        if (str_starts_with($url, '/')) {
            return !str_starts_with($url, '//') && !str_contains($url, '\\');
        }
        if (preg_match('/^mailto:[^@\s]+@[^@\s]+$/Di', $url) === 1 || preg_match('/^tel:\+?[0-9().\- ]{3,32}$/Di', $url) === 1) {
            return true;
        }
        $parts = parse_url($url);

        return is_array($parts) && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) && ($parts['host'] ?? '') !== '' && !isset($parts['user']);
    }

    private function copyItems(Menu $source, int $menuId, string $language): void
    {
        $map = [];
        foreach ($this->menus->items($source->id) as $item) {
            $target = $item->target;
            $type = $item->type;
            if ($type === 'content' && $target !== null) {
                $original = $this->items->findByUuid($target);
                $translation = $original === null ? null : ($this->items->translations($original->translationGroup)[$language] ?? null);
                $target = $translation?->uuid;
            } elseif ($type === 'term' && $target !== null) {
                $original = $this->taxonomies->findTerm($target);
                $translation = $original === null ? null : ($this->taxonomies->termTranslations($original->translationGroup)[$language] ?? null);
                $target = $translation?->uuid;
            }
            if (in_array($type, ['content', 'term'], true) && $target === null) {
                // No translation yet: keep the entry as a label so the structure survives.
                $type = 'label';
            }
            $map[$item->id] = $this->menus->insertItem([
                'uuid' => $this->ids->uuidBytes(),
                'menu_id' => $menuId,
                'parent_id' => $item->parentId === null ? null : ($map[$item->parentId] ?? null),
                'type' => $type,
                'target' => $type === 'label' ? null : $target,
                'url' => $item->url,
                'label' => $item->label ?? ($type === 'label' ? $this->fallbackLabel($item) : null),
                'attributes' => Json::encode(['new_tab' => $item->newTab]),
                'audience' => $item->audience,
                'sort' => $item->sort,
            ]);
        }
    }

    private function fallbackLabel(MenuItem $item): string
    {
        if ($item->type === 'content' && $item->target !== null) {
            return $this->items->findByUuid($item->target)->title ?? '—';
        }
        if ($item->type === 'term' && $item->target !== null) {
            return $this->taxonomies->findTerm($item->target)->name ?? '—';
        }

        return '—';
    }

    /**
     * @param array<int, MenuItem> $ordered in their new order
     */
    private function store(array $ordered): void
    {
        foreach (array_values($ordered) as $position => $item) {
            $this->menus->updateItem($item->id, ['sort' => $position + 1]);
        }
    }

    private function renumber(int $menuId, ?int $parentId): void
    {
        $this->store($this->menus->siblings($menuId, $parentId));
    }

    private function touch(Menu $menu): void
    {
        $this->menus->update($menu->id, ['updated_at' => $this->clock->now()]);
        $this->changed();
    }

    private function changed(): void
    {
        $this->events->dispatch(new FrontendChanged('menu'));
    }
}
