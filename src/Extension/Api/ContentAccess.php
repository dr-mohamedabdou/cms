<?php

declare(strict_types=1);

namespace Cms\Extension\Api;

/**
 * Content items as arrays in the content REST API's representation
 * (API_DOCUMENTATION.md §2.2). Reads need content.read and writes need
 * content.write. Every call is still checked against the acting user's
 * permissions, exactly as in the admin.
 *
 * @api
 */
interface ContentAccess
{
    /**
     * A live, public item, or any item the acting user may edit.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $uuid): ?array;

    /**
     * Live, public items of a type in a language, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function latest(string $type, string $language, int $limit = 10): array;

    /**
     * Creates a draft (title, slug, excerpt, fields, blocks, terms, seo).
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     *
     * @throws \Cms\Contracts\Validation\ValidationException
     * @throws \Cms\Contracts\Auth\AuthorizationException
     */
    public function create(string $type, string $language, array $input): array;

    /**
     * Updates an item, creating a revision.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     *
     * @throws \Cms\Contracts\Validation\ValidationException
     * @throws \Cms\Contracts\Auth\AuthorizationException
     */
    public function update(string $uuid, array $input): array;
}
