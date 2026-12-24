<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime\Services;

/**
 * Content in the REST API's representation, implemented by the content API
 * module (Cms\Api), which the engine must not depend on directly.
 *
 * @internal
 */
interface ContentGatewayInterface
{
    /**
     * @return array<string, mixed>|null
     */
    public function find(string $uuid): ?array;

    /**
     * @return array<string, mixed>|null
     */
    public function live(string $uuid): ?array;

    /**
     * @param list<string> $uuids
     *
     * @return array<string, array<string, mixed>>
     */
    public function liveMany(array $uuids): array;

    /**
     * @return array{status: string, item: ?string, target: ?string}
     */
    public function resolvePath(string $path): array;

    /**
     * @return list<array<string, mixed>>
     */
    public function latest(string $type, string $language, int $limit): array;

    /**
     * Live, public items of a type, narrowed and ordered by indexed fields.
     *
     * @param array<array-key, mixed> $where
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     *
     * @throws \Cms\Contracts\Validation\ValidationException
     */
    public function query(string $type, string $language, array $where, string $sort, int $limit, int $offset, string $search = ''): array;

    /**
     * Live, public items of a hierarchical type in tree order, each with
     * "parent" (UUID or null) and "depth".
     *
     * @return list<array<string, mixed>>
     */
    public function tree(string $type, string $language, ?string $root, int $depth): array;

    /**
     * A taxonomy's terms in a language, in tree order.
     *
     * @return list<array{uuid: string, name: string, slug: string, parent: ?string, depth: int}>
     */
    public function terms(string $taxonomy, string $language): array;

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function create(string $type, string $language, array $input): array;

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function update(string $uuid, array $input): array;
}
