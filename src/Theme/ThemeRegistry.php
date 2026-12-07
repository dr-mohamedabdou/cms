<?php

declare(strict_types=1);

namespace Cms\Theme;

use Cms\Foundation\Paths;
use Cms\Settings\CoreSettings;
use Cms\Settings\SettingsService;

/**
 * Themes found in extensions/themes (ADR-027). Themes are placed there by
 * the operator; uploading them from the admin arrives with the extension
 * engine (Phase 10).
 */
final class ThemeRegistry
{
    /** @var array<string, array{manifest: ?ThemeManifest, errors: list<array{0: string, 1: array<string, string>}>}>|null */
    private ?array $themes = null;

    public function __construct(private readonly Paths $paths, private readonly SettingsService $settings) {}

    /**
     * @return array<string, array{manifest: ?ThemeManifest, errors: list<array{0: string, 1: array<string, string>}>}> by directory name
     */
    public function all(): array
    {
        if ($this->themes === null) {
            $this->themes = [];
            $directories = glob($this->paths->extensions('themes') . '/*', GLOB_ONLYDIR) ?: [];
            sort($directories);
            foreach ($directories as $directory) {
                $slug = basename($directory);
                if (preg_match(ManifestValidator::SLUG, $slug) !== 1 || is_link($directory)) {
                    continue;
                }
                $this->themes[$slug] = ManifestValidator::load($directory);
            }
            foreach ($this->themes as $slug => $entry) {
                $parent = $entry['manifest']?->parent;
                if ($parent === null) {
                    continue;
                }
                $parentEntry = $this->themes[$parent] ?? null;
                if ($parentEntry === null || $parentEntry['manifest'] === null) {
                    $this->themes[$slug] = ['manifest' => null, 'errors' => [['themes.error.parent_missing', ['parent' => $parent]]]];
                } elseif ($parentEntry['manifest']->parent !== null) {
                    $this->themes[$slug] = ['manifest' => null, 'errors' => [['themes.error.parent_nested', ['parent' => $parent]]]];
                }
            }
        }

        return $this->themes;
    }

    public function forget(): void
    {
        $this->themes = null;
    }

    public function find(string $slug): ?ThemeManifest
    {
        return $this->all()[$slug]['manifest'] ?? null;
    }

    public function chain(string $slug): ?ThemeChain
    {
        $theme = $this->find($slug);
        if ($theme === null) {
            return null;
        }
        if ($theme->parent === null) {
            return new ThemeChain([$theme]);
        }
        $parent = $this->find($theme->parent);

        return $parent === null ? null : new ThemeChain([$theme, $parent]);
    }

    public function activeSlug(): string
    {
        return $this->settings->string(CoreSettings::SITE, 'active_theme');
    }

    /** The active theme, or null when it is missing or invalid (the core's own templates are used). */
    public function active(): ?ThemeChain
    {
        return $this->chain($this->activeSlug());
    }

    /**
     * The children of a theme, which depend on it.
     *
     * @return list<string>
     */
    public function childrenOf(string $slug): array
    {
        $children = [];
        foreach ($this->all() as $child => $entry) {
            if ($entry['manifest']?->parent === $slug) {
                $children[] = $child;
            }
        }

        return $children;
    }
}
