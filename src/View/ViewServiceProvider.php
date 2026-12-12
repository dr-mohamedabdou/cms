<?php

declare(strict_types=1);

namespace Cms\View;

use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Site\SiteContext;
use Cms\Contracts\View\ViewContextInterface;
use Cms\Contracts\View\ViewContextProviderInterface;
use Cms\Foundation\Application;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Response\Responses;
use Cms\I18n\LocaleFormatterFactory;
use Cms\I18n\Translator;
use Twig\Environment;

use function DI\autowire;
use function DI\factory;
use function DI\get;

final class ViewServiceProvider implements ServiceProviderInterface
{
    public function definitions(): array
    {
        return [
            // Optional constructor parameters are not autowired by PHP-DI: pass the application for extension catalogs.
            Translator::class => autowire()->constructorParameter('app', get(Application::class)),
            TranslatorInterface::class => get(Translator::class),
            Environment::class => factory([TwigFactory::class, 'create']),
            PageRenderer::class => factory(static function (Application $app, Environment $twig, Responses $responses, TranslatorInterface $translator, SiteContext $site, LocaleFormatterFactory $formatters): PageRenderer {
                $contexts = [];
                foreach ($app->providersImplementing(ViewContextProviderInterface::class) as $provider) {
                    foreach ($provider->viewContexts() as $class) {
                        $contexts[] = $app->make($class);
                    }
                }
                /** @var list<ViewContextInterface> $contexts */
                return new PageRenderer($twig, $responses, $translator, $site, $formatters, $contexts);
            }),
        ];
    }
}
