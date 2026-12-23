<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime;

use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Plugin\ManifestValidator;
use Cms\Foundation\Config\Config;
use Cms\Foundation\Paths;

/**
 * Loads the active plugins named in the state file before the container is
 * built (ADR-029): registers their autoloaders, creates their entry classes
 * and runs register(). Nothing is loaded before installation or in safe mode.
 * A plugin that cannot be loaded is reported, not loaded.
 *
 * @internal
 */
final class PluginLoader
{
    private function __construct() {}

    /**
     * @return list<PluginServiceProvider>
     */
    public static function providers(Paths $paths, Config $config): array
    {
        return [self::load($paths)];
    }

    public static function load(Paths $paths): PluginServiceProvider
    {
        $installed = is_file($paths->storage('installed.lock'));
        if (!$installed || SafeMode::isOn($paths)) {
            return new PluginServiceProvider([], [], StateFile::signature($paths), SafeMode::isOn($paths));
        }

        $loaded = [];
        $failures = [];
        foreach (StateFile::read($paths) as $slug => $state) {
            $directory = $paths->extensions('plugins/' . $slug);
            try {
                $loaded[$slug] = self::loadOne($state, $directory);
            } catch (\Throwable $e) {
                $failures[$slug] = $e;
            }
        }

        return new PluginServiceProvider($loaded, $failures, StateFile::signature($paths), false);
    }

    private static function loadOne(PluginState $state, string $directory): LoadedPlugin
    {
        if (!is_dir($directory) || is_link($directory)) {
            throw new \RuntimeException('The plugin directory is missing.');
        }
        $manifest = ManifestValidator::load($directory)['manifest'];
        if ($manifest === null) {
            throw new \RuntimeException('The plugin manifest is no longer valid.');
        }
        if ($manifest->version !== $state->version) {
            // New files on disk wait for the upgrade step (migrations, upgrade()).
            throw new UpgradePendingException($state->version, $manifest->version);
        }

        return self::instantiate($state, $directory);
    }

    /**
     * Registers the plugin's autoloader, creates its entry class and runs
     * register(). Used by the loader and by the lifecycle steps.
     */
    public static function instantiate(PluginState $state, string $directory): LoadedPlugin
    {
        $entry = $state->entry;
        foreach ($state->autoload as $namespace => $relative) {
            self::registerAutoloader($namespace, $directory . '/' . $relative);
        }
        if (!class_exists($entry) || !is_subclass_of($entry, PluginInterface::class)) {
            throw new \RuntimeException(sprintf('The entry class "%s" does not implement PluginInterface.', $entry));
        }
        $reflection = new \ReflectionClass($entry);
        $constructor = $reflection->getConstructor();
        if (!$reflection->isInstantiable() || ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0)) {
            throw new \RuntimeException(sprintf('The entry class "%s" needs a constructor without arguments.', $entry));
        }
        $instance = new $entry();
        $registration = new Registration($state->slug, $state->capabilities);
        $instance->register($registration);

        return new LoadedPlugin($state, $directory, $instance, $registration);
    }

    /**
     * Registers an autoloader once per namespace and directory in this
     * process; the registered closures are checked, so no state is kept. A
     * process that meets the same plugin in a second directory (a test after
     * another test's site was removed) loads the classes it has not loaded
     * yet from there.
     */
    private static function registerAutoloader(string $namespace, string $directory): void
    {
        $base = realpath($directory);
        if ($base === false) {
            throw new \RuntimeException('The autoload directory is missing.');
        }
        foreach (spl_autoload_functions() as $loader) {
            if ($loader instanceof \Closure) {
                $used = (new \ReflectionFunction($loader))->getClosureUsedVariables();
                if (($used['namespace'] ?? null) === $namespace && ($used['base'] ?? null) === $base) {
                    return;
                }
            }
        }
        spl_autoload_register(static function (string $class) use ($namespace, $base): void {
            if (!str_starts_with($class, $namespace)) {
                return;
            }
            $relative = substr($class, strlen($namespace));
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $relative) !== 1) {
                return;
            }
            $file = $base . '/' . str_replace('\\', '/', $relative) . '.php';
            if (is_file($file)) {
                (static function (string $file): void {
                    require_once $file;
                })($file);
            }
        });
    }
}
