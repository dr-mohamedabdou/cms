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
     * @return list<array<string, mixed>>
     */
    public function latest(string $type, string $language, int $limit): array;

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
