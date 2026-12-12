<?php

declare(strict_types=1);

namespace Cms\Extension\Plugin;

use Cms\Foundation\Paths;

/**
 * Plugins found in {site root}/extensions/plugins.
 *
 * @internal
 */
final class PluginDiscovery
{
    /** @var array<string, array{manifest: ?PluginManifest, errors: list<array{0: string, 1: array<string, string>}>}>|null */
    private ?array $plugins = null;

    public function __construct(private readonly Paths $paths) {}

    public function directory(): string
    {
        return $this->paths->extensions('plugins');
    }

    /**
     * @return array<string, array{manifest: ?PluginManifest, errors: list<array{0: string, 1: array<string, string>}>}> by directory name
     */
    public function all(): array
    {
        if ($this->plugins === null) {
            $this->plugins = [];
            $directories = glob($this->directory() . '/*', GLOB_ONLYDIR) ?: [];
            sort($directories);
            foreach ($directories as $directory) {
                $slug = basename($directory);
                if (preg_match(ManifestValidator::SLUG, $slug) !== 1 || is_link($directory)) {
                    continue;
                }
                $this->plugins[$slug] = ManifestValidator::load($directory);
            }
        }

        return $this->plugins;
    }

    public function find(string $slug): ?PluginManifest
    {
        return $this->all()[$slug]['manifest'] ?? null;
    }

    public function forget(): void
    {
        $this->plugins = null;
    }
}
