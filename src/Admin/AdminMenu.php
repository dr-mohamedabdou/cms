<?php

declare(strict_types=1);

namespace Cms\Admin;

use Cms\Contracts\Admin\AdminMenuItem;
use Cms\Contracts\Admin\AdminMenuProviderInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Foundation\Application;
use Cms\Http\Routing\Route;

/**
 * The admin navigation, collected from every AdminMenuProviderInterface and
 * filtered for the current user.
 */
final readonly class AdminMenu
{
    /** Order of the built-in sections; extension sections follow. */
    private const array SECTIONS = [AdminMenuItem::SECTION_MAIN, AdminMenuItem::SECTION_CONTENT, AdminMenuItem::SECTION_APPEARANCE, AdminMenuItem::SECTION_REPORTS, AdminMenuItem::SECTION_USERS, AdminMenuItem::SECTION_SETTINGS, AdminMenuItem::SECTION_SYSTEM];

    /**
     * @param list<AdminMenuItem> $items
     */
    public function __construct(private array $items, private AuthorizerInterface $authorizer) {}

    public static function fromProviders(Application $app, AuthorizerInterface $authorizer): self
    {
        $items = [];
        $ids = [];
        foreach ($app->providersImplementing(AdminMenuProviderInterface::class) as $provider) {
            foreach ($provider->adminMenu() as $item) {
                if (isset($ids[$item->id])) {
                    throw new \LogicException(sprintf('Admin menu item "%s" is defined twice.', $item->id));
                }
                $ids[$item->id] = true;
                $items[] = $item;
            }
        }

        return new self($items, $authorizer);
    }

    /**
     * Sections with the items the current user may open, in display order.
     *
     * @return list<array{key: string, items: list<array{item: AdminMenuItem, current: bool}>}>
     */
    public function sections(string $currentPath): array
    {
        $visible = array_filter($this->items, fn(AdminMenuItem $item): bool => $this->visible($item));
        usort($visible, static fn(AdminMenuItem $a, AdminMenuItem $b): int => [$a->order, $a->id] <=> [$b->order, $b->id]);
        $current = $this->currentItem($visible, $currentPath);

        $grouped = [];
        foreach ($visible as $item) {
            $grouped[$item->section][] = ['item' => $item, 'current' => $item === $current];
        }
        $order = array_flip(self::SECTIONS);
        uksort($grouped, static fn(string $a, string $b): int => [$order[$a] ?? PHP_INT_MAX, $a] <=> [$order[$b] ?? PHP_INT_MAX, $b]);

        $sections = [];
        foreach ($grouped as $key => $items) {
            $sections[] = ['key' => $key, 'items' => $items];
        }

        return $sections;
    }

    private function visible(AdminMenuItem $item): bool
    {
        return $item->permission === Route::AUTHENTICATED || $this->authorizer->isAllowed($item->permission);
    }

    /**
     * The item whose path (or an active prefix) is the longest match of the current path.
     *
     * @param array<AdminMenuItem> $items
     */
    private function currentItem(array $items, string $path): ?AdminMenuItem
    {
        $best = null;
        $bestLength = -1;
        foreach ($items as $item) {
            foreach ([$item->path, ...$item->activePrefixes] as $prefix) {
                $matches = $path === $prefix || ($prefix !== '/admin' && str_starts_with($path, rtrim($prefix, '/') . '/'));
                if ($matches && strlen($prefix) > $bestLength) {
                    $best = $item;
                    $bestLength = strlen($prefix);
                }
            }
        }

        return $best;
    }
}
