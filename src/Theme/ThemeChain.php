<?php

declare(strict_types=1);

namespace Cms\Theme;

/**
 * The active theme and, for a child theme, its parent (ADR-027): lookups go
 * child first. A child inherits its parent's menu locations, regions,
 * selectable templates and settings unless it declares its own.
 */
final readonly class ThemeChain
{
    /**
     * @param list<ThemeManifest> $themes the theme first, then its parent
     */
    public function __construct(public array $themes)
    {
        if ($themes === []) {
            throw new \InvalidArgumentException('A theme chain needs a theme.');
        }
    }

    public function theme(): ThemeManifest
    {
        return $this->themes[0];
    }

    public function slug(): string
    {
        return $this->themes[0]->slug;
    }

    /**
     * @return list<string> template directories, child first
     */
    public function templateDirectories(): array
    {
        return array_map(static fn(ThemeManifest $t): string => $t->path . '/templates', $this->themes);
    }

    /**
     * @return array<string, array<string, string>>
     */
    public function menuLocations(): array
    {
        return $this->first(static fn(ThemeManifest $t): array => $t->menuLocations);
    }

    /**
     * @return array<string, array<string, string>>
     */
    public function regions(): array
    {
        return $this->first(static fn(ThemeManifest $t): array => $t->regions);
    }

    /**
     * @return array<string, array<string, array<string, string>>>
     */
    public function templates(): array
    {
        return $this->first(static fn(ThemeManifest $t): array => $t->templates);
    }

    /**
     * @return array<string, ThemeSetting>
     */
    public function settings(): array
    {
        return $this->first(static fn(ThemeManifest $t): array => $t->settings);
    }

    /**
     * Block patterns (ADR-032): a child theme's pattern replaces its parent's of the same key.
     *
     * @return array<string, array{titles: array<string, string>, path: string}> key => titles and the theme directory
     */
    public function patterns(): array
    {
        $patterns = [];
        foreach (array_reverse($this->themes) as $theme) {
            foreach ($theme->patterns as $key => $titles) {
                $patterns[$key] = ['titles' => $titles, 'path' => $theme->path];
            }
        }

        return $patterns;
    }

    /**
     * Selectable templates for a content type: its own and those for every type.
     *
     * @return array<string, array<string, string>> template => labels
     */
    public function templatesFor(string $type): array
    {
        $templates = $this->templates();

        return ($templates[$type] ?? []) + ($templates['*'] ?? []);
    }

    /**
     * @template T of array
     *
     * @param \Closure(ThemeManifest): T $read
     *
     * @return T
     */
    private function first(\Closure $read): array
    {
        foreach ($this->themes as $theme) {
            $value = $read($theme);
            if ($value !== []) {
                return $value;
            }
        }

        return $read($this->themes[0]);
    }
}
