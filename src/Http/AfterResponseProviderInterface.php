<?php

declare(strict_types=1);

namespace Cms\Http;

/**
 * Implemented by service providers that add work after the response.
 *
 * @internal
 */
interface AfterResponseProviderInterface
{
    /**
     * @return list<class-string<AfterResponseInterface>>
     */
    public function afterResponse(): array;
}
