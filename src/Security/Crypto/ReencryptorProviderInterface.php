<?php

declare(strict_types=1);

namespace Cms\Security\Crypto;

/**
 * Implemented by service providers whose module stores encrypted values.
 */
interface ReencryptorProviderInterface
{
    /**
     * @return list<class-string<ReencryptorInterface>>
     */
    public function reencryptors(): array;
}
