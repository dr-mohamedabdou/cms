<?php

declare(strict_types=1);

namespace Cms\Theme;

use Twig\Loader\FilesystemLoader;
use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * Template lookup for a theme (ADR-027): the theme, then its parent, then
 * the core's frontend templates. A core block template
 * ("content/blocks/{name}.html.twig") is replaced by the theme's
 * "blocks/core/{name}.html.twig" when the theme has one.
 *
 * @internal
 */
final readonly class ThemeLoader implements LoaderInterface
{
    private const string BLOCK = '#^content/blocks/([a-z0-9_]+)\.html\.twig$#D';

    public function __construct(private FilesystemLoader $all, private ?FilesystemLoader $theme) {}

    public function getSourceContext(string $name): Source
    {
        return $this->all->getSourceContext($this->map($name));
    }

    public function getCacheKey(string $name): string
    {
        return $this->all->getCacheKey($this->map($name));
    }

    public function isFresh(string $name, int $time): bool
    {
        return $this->all->isFresh($this->map($name), $time);
    }

    public function exists(string $name): bool
    {
        return $this->all->exists($this->map($name));
    }

    private function map(string $name): string
    {
        if ($this->theme !== null && preg_match(self::BLOCK, $name, $m) === 1) {
            $override = 'blocks/core/' . $m[1] . '.html.twig';
            if ($this->theme->exists($override)) {
                return $override;
            }
        }

        return $name;
    }
}
