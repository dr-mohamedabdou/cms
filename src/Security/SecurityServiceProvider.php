<?php

declare(strict_types=1);

namespace Cms\Security;

use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Security\Crypto\Encrypter;
use Cms\Security\Crypto\Keyring;

use function DI\autowire;
use function DI\factory;
use function DI\get;

final class SecurityServiceProvider implements ServiceProviderInterface
{
    public function definitions(): array
    {
        return [
            ActorContext::class => autowire(),
            AuthorizerInterface::class => get(ActorAuthorizer::class),
            // Resolved lazily: config/app.php has no key before installation.
            Keyring::class => factory([Keyring::class, 'fromConfig']),
            Encrypter::class => autowire(),
        ];
    }
}
