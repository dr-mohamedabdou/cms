<?php

declare(strict_types=1);

namespace Cms\View;

use Cms\Foundation\Application;
use Cms\Foundation\Environment;
use Cms\Foundation\Paths;
use Twig\Environment as Twig;
use Twig\Loader\FilesystemLoader;

/**
 * Twig for core views (installer now, admin from Phase 5). Auto-escaping is
 * always on and undefined variables are errors (CLAUDE.md rule 7).
 */
final class TwigFactory
{
    private function __construct() {}

    public static function create(Paths $paths, Application $app): Twig
    {
        $production = $app->environment() === Environment::Production;

        $twig = new Twig(new FilesystemLoader($paths->resources('views')), [
            'autoescape' => 'html',
            'strict_variables' => true,
            'cache' => $production ? $paths->cache('twig') : false,
            'auto_reload' => !$production,
        ]);
        foreach ($app->providersImplementing(TwigExtensionProviderInterface::class) as $provider) {
            foreach ($provider->twigExtensions() as $class) {
                $twig->addExtension($app->make($class));
            }
        }

        return $twig;
    }
}
