<?php

declare(strict_types=1);

namespace Cms\Security;

use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Security\Crypto\Encrypter;
use Cms\Security\Crypto\Keyring;

use function DI\autowire;
use function DI\factory;

final class SecurityServiceProvider implements ServiceProviderInterface
{
    public function definitions(): array
    {
        return [
            ActorContext::class => autowire(),
            // Resolved lazily: config/app.php has no key before installation.
            Keyring::class => factory([Keyring::class, 'fromConfig']),
            Encrypter::class => autowire(),
        ];
    }
}
