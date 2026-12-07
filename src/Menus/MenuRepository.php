<?php

declare(strict_types=1);

namespace Cms\Menus;

use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;

/**
 * @internal
 */
final readonly class MenuRepository
{
    public function __construct(private Connection $db) {}

    /**
     * @return list<Menu>
     */
    public function all(?string $language = null): array
    {
        $query = $this->db->table('menus')->orderBy('key')->orderBy('language_code');
        if ($language !== null) {
            $query->where('language_code', $language);
        }

        return array_map(Menu::fromRow(...), $query->get());
    }

    public function find(string $uuid): ?Menu
    {
        $bytes = self::bytes($uuid);
        $row = $bytes === null ? null : $this->db->table('menus')->where('uuid', $bytes)->first();

        return $row === null ? null : Menu::fromRow($row);
    }

    public function findById(int $id): ?Menu
    {
        $row = $this->db->table('menus')->where('id', $id)->first();

        return $row === null ? null : Menu::fromRow($row);
    }

    public function findByKey(string $key, string $language): ?Menu
    {
        $row = $this->db->table('menus')->where('key', $key)->where('language_code', $language)->first();

        return $row === null ? null : Menu::fromRow($row);
    }

    /**
     * @return array<string, Menu> language => menu
     */
    public function translations(string $group): array
    {
        $result = [];
        foreach ($this->db->table('menus')->where('translation_group_uuid', IdGenerator::uuidToBytes($group))->get() as $row) {
            $menu = Menu::fromRow($row);
            $result[$menu->language] = $menu;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $values
     */
    public function insert(array $values): int
    {
        return $this->db->table('menus')->insertGetId($values);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function update(int $id, array $values): void
    {
        $this->db->table('menus')->where('id', $id)->update($values);
    }

    public function delete(int $id): void
    {
        $this->db->table('menus')->where('id', $id)->delete();
    }

    /**
     * Items of a menu, parents before children, each level in order.
     *
     * @return list<MenuItem>
     */
    public function items(int $menuId): array
    {
        $rows = $this->db->table('menu_items')->where('menu_id', $menuId)->orderBy('sort')->orderBy('id')->get();
        $items = array_map(MenuItem::fromRow(...), $rows);
        $byParent = [];
        foreach ($items as $item) {
            $byParent[$item->parentId ?? 0][] = $item;
        }
        $ordered = [];
        $walk = static function (int $parent) use (&$walk, &$ordered, $byParent): void {
            foreach ($byParent[$parent] ?? [] as $item) {
                $ordered[] = $item;
                $walk($item->id);
            }
        };
        $walk(0);

        return $ordered;
    }

    public function findItem(string $uuid): ?MenuItem
    {
        $bytes = self::bytes($uuid);
        $row = $bytes === null ? null : $this->db->table('menu_items')->where('uuid', $bytes)->first();

        return $row === null ? null : MenuItem::fromRow($row);
    }

    public function findItemById(int $id): ?MenuItem
    {
        $row = $this->db->table('menu_items')->where('id', $id)->first();

        return $row === null ? null : MenuItem::fromRow($row);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function insertItem(array $values): int
    {
        return $this->db->table('menu_items')->insertGetId($values);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function updateItem(int $id, array $values): void
    {
        $this->db->table('menu_items')->where('id', $id)->update($values);
    }

    public function deleteItem(int $id): void
    {
        $this->db->table('menu_items')->where('id', $id)->delete();
    }

    /**
     * @return list<MenuItem> siblings in order
     */
    public function siblings(int $menuId, ?int $parentId): array
    {
        $query = $this->db->table('menu_items')->where('menu_id', $menuId)->orderBy('sort')->orderBy('id');
        $parentId === null ? $query->whereNull('parent_id') : $query->where('parent_id', $parentId);

        return array_map(MenuItem::fromRow(...), $query->get());
    }

    public function depth(int $itemId): int
    {
        $depth = 0;
        $item = $this->findItemById($itemId);
        while ($item !== null && $depth < 10) {
            $depth++;
            $item = $item->parentId === null ? null : $this->findItemById($item->parentId);
        }

        return $depth;
    }

    /** Levels below an item, the item excluded. */
    public function height(int $itemId): int
    {
        $children = $this->db->table('menu_items')->select('id')->where('parent_id', $itemId)->get();
        $height = 0;
        foreach ($children as $row) {
            $height = max($height, 1 + $this->height(Row::int($row, 'id')));
        }

        return $height;
    }

    /**
     * @return array<string, int> location => menu id, for a theme and language
     */
    public function assignments(string $theme, string $language): array
    {
        $result = [];
        foreach ($this->db->table('menu_location_assignments')->where('theme_slug', $theme)->where('language_code', $language)->get() as $row) {
            $result[Row::string($row, 'location')] = Row::int($row, 'menu_id');
        }

        return $result;
    }

    public function assign(string $theme, string $location, string $language, ?int $menuId): void
    {
        $this->db->table('menu_location_assignments')->where('theme_slug', $theme)->where('location', $location)->where('language_code', $language)->delete();
        if ($menuId !== null) {
            $this->db->table('menu_location_assignments')->insert(['theme_slug' => $theme, 'location' => $location, 'language_code' => $language, 'menu_id' => $menuId]);
        }
    }

    public function keyTaken(string $key, string $language, ?int $exceptId): bool
    {
        $query = $this->db->table('menus')->where('key', $key)->where('language_code', $language);
        if ($exceptId !== null) {
            $query->where('id', '!=', $exceptId);
        }

        return $query->exists();
    }

    private static function bytes(string $uuid): ?string
    {
        try {
            return IdGenerator::uuidToBytes($uuid);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
