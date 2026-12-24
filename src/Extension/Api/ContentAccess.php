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
     * A live, public item exactly as visitors see it (ADR-041): its
     * published revision, whoever acts. Null for an unknown item or one
     * that is not live and public.
     *
     * @return array<string, mixed>|null
     */
    public function live(string $uuid): ?array;

    /**
     * Several live, public items as visitors see them, in one lookup
     * (ADR-043): at most 200 UUIDs, keyed by UUID in the order asked. Items
     * that are unknown or not live and public are left out, as live() would
     * return null for them.
     *
     * @param list<string> $uuids
     *
     * @return array<string, array<string, mixed>>
     *
     * @throws \InvalidArgumentException when more than 200 UUIDs are given
     */
    public function liveMany(array $uuids): array;

    /**
     * What a site path (as written in content, such as "/about" or
     * "/ar/عن?x=1#top"; the query and fragment are ignored) leads to on the
     * public site (ADR-041), without counting redirect hits: "status" is
     * "ok" (a live, public item, a home, archive, term or search page, a
     * plugin's or the core's own route, or a public file directory),
     * "redirect" ("target" is where a managed redirect or a changed address
     * sends it), "gone" (a 410 redirect), "unavailable" (an item that is not
     * live and public: a draft, scheduled, archived, restricted or trashed
     * item) or "missing" (nothing, or not a site path). "item" is the item's
     * UUID for "ok" and "unavailable" items, otherwise null.
     *
     * @return array{status: string, item: ?string, target: ?string}
     */
    public function resolvePath(string $path): array;

    /**
     * Live, public items of a type in a language, newest first. Listings
     * (latest(), query(), tree()) show each item as visitors see it, its
     * published revision, whoever acts (ADR-041).
     *
     * @return list<array<string, mixed>>
     */
    public function latest(string $type, string $language, int $limit = 10): array;

    /**
     * Live, public items of a type in a language, narrowed and ordered by
     * the type's indexed fields (ADR-038). $where maps a field key to a
     * value (equal), null (no value), a list (any of them, at most 50) or
     * operators: ["gte" => ..., "lt" => ...]. Dates and times are ISO 8601
     * strings or "now". $sort is "published", "title" or an indexed field
     * key, with "-" in front for descending. $limit is 1 to 50. $search
     * (ADR-039), when not empty, keeps items whose title or summary
     * contains it (at most 100 characters are used). A key
     * "taxonomy:{key}" (ADR-040) keeps items with a term of that taxonomy:
     * a term UUID or a list of at most 50, in $language; the taxonomy must
     * apply to $type. At most 5 such keys.
     *
     * @param array<string, mixed> $where
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     *
     * @throws \Cms\Contracts\Validation\ValidationException a field that is not indexed, a value of the wrong kind, or a term of another taxonomy or language
     */
    public function query(string $type, string $language, array $where = [], string $sort = '-published', int $limit = 10, int $offset = 0, string $search = ''): array;

    /**
     * Live, public items of a hierarchical type in a language, in tree
     * order (ADR-039): each item in the representation of find(), plus
     * "parent" (its parent's UUID, or null) and "depth" (0 for $root, or for
     * top-level items when $root is null). Children follow their parent by
     * menu order and title. An item whose parent is not live and public is
     * left out with what lies under it. At most 500 items, $depth 0 to 10;
     * an unknown or hidden $root gives an empty list.
     *
     * @return list<array<string, mixed>>
     */
    public function tree(string $type, string $language, ?string $root = null, int $depth = 6): array;

    /**
     * The terms of a taxonomy in a language, in tree order (ADR-040):
     * "uuid", "name", "slug", "parent" (the parent term's UUID, or null) and
     * "depth" (0 at the top). At most 500; an unknown taxonomy gives an
     * empty list.
     *
     * @return list<array{uuid: string, name: string, slug: string, parent: ?string, depth: int}>
     */
    public function terms(string $taxonomy, string $language): array;

    /**
     * The content types (ADR-035): key, name by locale, whether items form a
     * tree, and whether the type's workflow has a review step ("in_review").
     * Needs the acting user's content.view.
     *
     * @return list<array{key: string, name: array<string, string>, hierarchical: bool, review: bool}>
     */
    public function types(): array;

    /**
     * A type's items in one language, for pickers (ADR-035): in tree order
     * (children after their parent, by title), with their depth and
     * translation group. Trashed items are left out; at most $limit (1 to
     * 500), the most recently changed first when there are more. Needs the
     * acting user's content.view.
     *
     * @return list<array{uuid: string, group: string, title: string, depth: int}>
     */
    public function outline(string $type, string $language, int $limit = 200): array;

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
