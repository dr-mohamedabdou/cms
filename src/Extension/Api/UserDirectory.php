<?php

declare(strict_types=1);

namespace Cms\Extension\Api;

/**
 * Public profile data of users: never hashes, secrets or sign-in details.
 *
 * @api
 */
interface UserDirectory
{
    /**
     * A user's public profile, by UUID, or null.
     *
     * @return array{uuid: string, display_name: string, locale: string|null}|null
     */
    public function find(string $uuid): ?array;

    /**
     * The acting user, or null for anonymous visitors and the system.
     *
     * @return array{uuid: string, display_name: string, locale: string|null}|null
     */
    public function current(): ?array;

    /** Whether the acting user holds a permission. */
    public function can(string $permission): bool;

    /**
     * Active users whose display name contains the text (case-insensitive),
     * by name, for pickers: at most $limit (1 to 500). E-mail addresses are
     * never searched or returned.
     *
     * @return list<array{uuid: string, display_name: string, locale: string|null}>
     */
    public function search(string $text, int $limit = 20): array;

    /** Whether a user is active and holds a permission (a super administrator holds every one). */
    public function holds(string $uuid, string $permission): bool;
}
