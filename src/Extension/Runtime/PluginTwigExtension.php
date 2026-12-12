<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * The Twig functions plugins register for themes ("{slug}_{name}"). Their
 * output is escaped like any other value.
 *
 * @internal
 */
final class PluginTwigExtension extends AbstractExtension
{
    public function __construct(private readonly PluginRuntime $runtime) {}

    public function getFunctions(): array
    {
        $functions = [];
        foreach ($this->runtime->provider()?->plugins() ?? [] as $slug => $plugin) {
            foreach ($plugin->registration->twigFunctions as $name => $handler) {
                $functions[] = new TwigFunction($name, fn(mixed ...$arguments): mixed => $this->runtime->twigFunction($slug, $handler, array_values($arguments)));
            }
        }

        return $functions;
    }
}
