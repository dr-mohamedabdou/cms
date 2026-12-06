<?php

declare(strict_types=1);

namespace Cms\Mail;

use Cms\Contracts\Mail\MailerInterface;
use Cms\Foundation\Container\ServiceProviderInterface;

use function DI\factory;

final class MailServiceProvider implements ServiceProviderInterface
{
    public function definitions(): array
    {
        return [
            MailerInterface::class => factory([MailerFactory::class, 'create']),
        ];
    }
}
