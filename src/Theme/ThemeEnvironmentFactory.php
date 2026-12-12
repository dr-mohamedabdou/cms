<?php

declare(strict_types=1);

namespace Cms\Theme;

use Cms\Foundation\Application;
use Cms\Foundation\Environment as AppEnvironment;
use Cms\Foundation\Paths;
use Cms\View\TwigExtensionProviderInterface;
use Cms\View\TwigPathProviderInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Builds the Twig environment for a theme chain, or for the core's own
 * frontend templates when no valid theme is active (ADR-027). Auto-escaping
 * is always on; undefined variables are empty, as theme authors expect.
 *
 * @internal
 */
final class ThemeEnvironmentFactory
{
    /** @var array<string, Environment> */
    private array $environments = [];

    public function __construct(
        private readonly Paths $paths,
        private readonly Application $app,
        private readonly ThemeTwigExtension $extension,
    ) {}

    public function for(?ThemeChain $chain): Environment
    {
        $key = $chain === null ? '' : implode('|', array_map(static fn(ThemeManifest $t): string => $t->slug . '@' . $t->version, $chain->themes));

        return $this->environments[$key] ??= $this->create($chain, $key);
    }

    private function create(?ThemeChain $chain, string $key): Environment
    {
        $themeDirectories = $chain?->templateDirectories() ?? [];
        $all = new FilesystemLoader([...$themeDirectories, $this->paths->resources('views/frontend'), $this->paths->resources('views')]);
        $all->addPath($this->paths->resources('views/frontend/core'), 'core');
        foreach ($this->app->providersImplementing(TwigPathProviderInterface::class) as $provider) {
            foreach ($provider->twigPaths() as $namespace => $directory) {
                if (is_dir($directory) && $namespace !== 'core') {
                    $all->addPath($directory, $namespace);
                }
            }
        }
        $production = $this->app->environment() === AppEnvironment::Production;

        $twig = new Environment(new ThemeLoader($all, $themeDirectories === [] ? null : new FilesystemLoader($themeDirectories)), [
            'autoescape' => 'html',
            'strict_variables' => false,
            'cache' => $production ? $this->paths->cache('twig-theme/' . ($key === '' ? 'core' : hash('xxh128', $key))) : false,
            'auto_reload' => !$production,
        ]);
        foreach ($this->app->providersImplementing(TwigExtensionProviderInterface::class) as $provider) {
            foreach ($provider->twigExtensions() as $class) {
                $twig->addExtension($this->app->make($class));
            }
        }
        $twig->addExtension($this->extension);
        foreach ($this->app->providersImplementing(ThemeExtensionProviderInterface::class) as $provider) {
            foreach ($provider->themeTwigExtensions() as $class) {
                $twig->addExtension($this->app->make($class));
            }
        }
        if ($chain !== null) {
            ThemeSandbox::enable($twig);
        }

        return $twig;
    }
}
