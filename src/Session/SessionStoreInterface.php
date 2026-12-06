<?php

declare(strict_types=1);

namespace Cms\Session;

interface SessionStoreInterface
{
    /**
     * @return array<string, mixed>|null
     */
    public function read(string $id): ?array;

    /**
     * @param array<string, mixed> $data
     */
    public function write(string $id, array $data): void;

    public function destroy(string $id): void;

    /** Removes sessions idle for longer than $maxIdleSeconds. */
    public function gc(int $maxIdleSeconds): void;
}
