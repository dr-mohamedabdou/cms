<?php

declare(strict_types=1);

namespace Cms\View;

use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\I18n\Translator;
use Twig\Environment;

use function DI\factory;
use function DI\get;

final class ViewServiceProvider implements ServiceProviderInterface
{
    public function definitions(): array
    {
        return [
            TranslatorInterface::class => get(Translator::class),
            Environment::class => factory([TwigFactory::class, 'create']),
        ];
    }
}
