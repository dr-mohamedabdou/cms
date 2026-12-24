<?php

declare(strict_types=1);

namespace Cms\Extension\Api;

/**
 * The site's managed redirects (capability redirects.manage, ADR-041), read
 * and created through the core redirects manager: the same validation, loop
 * protection, permission (redirects.manage, held by the acting user) and
 * audit entry as the Redirects screen.
 *
 * @api
 */
interface RedirectAccess
{
    /** The most redirects one list() call returns. */
    public const int MAX_LIMIT = 500;

    /** The most redirects one createMany() call takes. */
    public const int MAX_BATCH = 1000;

    /**
     * Redirects, oldest first: "uuid", "source" (a decoded site path with its
     * language prefix), "target" (a site path or an http(s) URL; null for
     * 410), "status" (301, 302, 307, 308 or 410) and "hits". "total" counts
     * every redirect. $limit is clamped to 1 to MAX_LIMIT.
     *
     * @return array{total: int, items: list<array{uuid: string, source: string, target: ?string, status: int, hits: int}>}
     *
     * @throws \Cms\Contracts\Auth\AuthorizationException the acting user may not manage redirects
     */
    public function list(int $offset = 0, int $limit = 100): array;

    /**
     * Whether a redirect already has the source path $source (compared as the
     * redirects manager stores it: decoded, without a trailing slash).
     *
     * @throws \Cms\Contracts\Auth\AuthorizationException the acting user may not manage redirects
     */
    public function exists(string $source): bool;

    /**
     * Creates a redirect from $source to $target with $status, as the acting
     * user. $target is ignored for 410.
     *
     * @return array{uuid: string, source: string, target: ?string, status: int, hits: int}
     *
     * @throws \Cms\Contracts\Validation\ValidationException an invalid or reserved source, an existing source, an invalid target or status, or a loop
     * @throws \Cms\Contracts\Auth\AuthorizationException the acting user may not manage redirects
     */
    public function create(string $source, ?string $target, int $status): array;

    /**
     * Creates several redirects, all or none, as the acting user: each row
     * ({source, target, status}) is checked as create() checks it, against
     * the stored redirects and the rows before it. When any row is refused,
     * nothing is stored or audited and the ValidationException's keys are
     * "{row index}.{field}" (field: source, target or status).
     *
     * @param list<array{source: string, target: ?string, status: int}> $rows at most MAX_BATCH
     *
     * @return list<array{uuid: string, source: string, target: ?string, status: int, hits: int}>
     *
     * @throws \Cms\Contracts\Validation\ValidationException a refused row, or more than MAX_BATCH rows
     * @throws \Cms\Contracts\Auth\AuthorizationException the acting user may not manage redirects
     */
    public function createMany(array $rows): array;
}
