<?php

declare(strict_types=1);

namespace Cms\Content\Block;

/**
 * Supplies the blocks of a reusable block item for rendering.
 *
 * @internal
 */
interface ReusableBlockSource
{
    /**
     * The blocks of the published revision (or, when $preview is true, the
     * working revision) of the reusable block with this UUID; null when it
     * does not exist, is not published (outside preview) or is in the trash.
     *
     * @return list<array<mixed>>|null
     */
    public function blocks(string $uuid, bool $preview): ?array;
}
