<?php

declare(strict_types=1);

namespace Cms\Contracts\Content;

/**
 * Implemented by service providers that add block types.
 */
interface BlockTypeProviderInterface
{
    /**
     * The block type classes this provider adds.
     *
     * @return list<class-string<BlockTypeInterface>> built by the container
     */
    public function blockTypes(): array;
}
