<?php

declare(strict_types=1);

namespace Cms\Content\Item;

use Cms\Auth\Password\PasswordHasher;
use Cms\Database\Connection;
use Cms\Database\Row;
use Psr\Clock\ClockInterface;

/**
 * Read-side helpers for the frontend (Phase 8) and the admin: language
 * switcher data and visibility rules (ADR-025). Enforcement on public pages
 * arrives with the frontend.
 */
final readonly class ContentReader
{
    public function __construct(
        private ContentItemRepository $items,
        private Connection $db,
        private ClockInterface $clock,
        private PasswordHasher $hasher,
    ) {}

    /**
     * The item's translations for a language switcher, including the item
     * itself; `live` says whether each one can be shown on the site now.
     *
     * @return list<array{language: string, uuid: string, title: string, slug: string, status: string, live: bool}>
     */
    public function switcher(ContentItem $item): array
    {
        $now = $this->clock->now();
        $entries = [];
        foreach ($this->items->translations($item->translationGroup) as $language => $translation) {
            if ($translation->isTrashed()) {
                continue;
            }
            $entries[] = [
                'language' => $language,
                'uuid' => $translation->uuid,
                'title' => $translation->title,
                'slug' => $translation->slug,
                'status' => $translation->status,
                'live' => $translation->isLive($now),
            ];
        }

        return $entries;
    }

    /**
     * Whether a visitor may see a live item.
     *
     * @param int|null $userId the signed-in user, if any
     * @param bool $staff whether that user may view content in the administration
     * @param bool $unlocked whether the visitor has entered the item's password
     */
    public function isVisible(ContentItem $item, ?int $userId, bool $staff, bool $unlocked): bool
    {
        return match ($item->visibility) {
            'public' => true,
            'private' => $staff,
            'roles' => $userId !== null && ($staff || $this->userHasVisibilityRole($item->id, $userId)),
            'password' => $staff || $unlocked,
            default => false,
        };
    }

    public function checkPassword(ContentItem $item, #[\SensitiveParameter] string $password): bool
    {
        $hash = $this->db->table('content_items')->where('id', $item->id)->value('password_hash');

        return $item->visibility === 'password' && is_string($hash) && $this->hasher->verify($password, $hash);
    }

    /**
     * Role slugs an item with `roles` visibility is shown to.
     *
     * @return list<string>
     */
    public function visibilityRoles(ContentItem $item): array
    {
        $roles = $this->db->quoteTable('roles');
        $links = $this->db->quoteTable('content_visibility_roles');

        return array_map(
            static fn(array $row): string => Row::string($row, 'slug'),
            $this->db->select("SELECT r.`slug` FROM {$links} v JOIN {$roles} r ON r.`id` = v.`role_id` WHERE v.`content_item_id` = ? ORDER BY r.`slug`", [$item->id]),
        );
    }

    private function userHasVisibilityRole(int $itemId, int $userId): bool
    {
        $links = $this->db->quoteTable('content_visibility_roles');
        $userRoles = $this->db->quoteTable('user_roles');

        return $this->db->scalar("SELECT 1 FROM {$links} v JOIN {$userRoles} ur ON ur.`role_id` = v.`role_id` WHERE v.`content_item_id` = ? AND ur.`user_id` = ? LIMIT 1", [$itemId, $userId]) !== null;
    }
}
