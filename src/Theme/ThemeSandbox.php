<?php

declare(strict_types=1);

namespace Cms\Theme;

use Twig\Environment;
use Twig\Extension\SandboxExtension;
use Twig\Sandbox\SecurityPolicy;

/**
 * The Twig sandbox every theme renders in (ADR-029, SECURITY.md). It runs in
 * global, strict mode, so the theme's templates and the core templates it
 * includes all follow one policy:
 *
 * - Tags: an allow-list. There is no `sandbox`, `deprecated` or `cache`.
 * - Filters, functions and tests: those the CMS and its plugins register,
 *   except a deny-list. There is no `raw`, so a theme cannot print unescaped
 *   data; HTML the core has sanitized arrives as safe markup from its own
 *   functions. There is no `constant`, `source`, `template_from_string`
 *   or `dump`.
 * - Methods and properties: none. Templates get arrays, not objects.
 *
 * Themes that need more cannot get it; logic belongs in plugins.
 *
 * @internal
 */
final class ThemeSandbox
{
    public const array TAGS = ['apply', 'block', 'embed', 'extends', 'for', 'from', 'if', 'import', 'include', 'macro', 'set', 'use', 'verbatim', 'with'];

    public const array DENIED_FILTERS = ['raw'];

    public const array DENIED_FUNCTIONS = ['constant', 'source', 'template_from_string', 'dump'];

    public const array DENIED_TESTS = ['constant'];

    private function __construct() {}

    /**
     * Adds the sandbox to an environment whose extensions are all registered.
     */
    public static function enable(Environment $twig): void
    {
        $filters = $functions = $tests = [];
        foreach ($twig->getExtensions() as $extension) {
            foreach ($extension->getFilters() as $filter) {
                $filters[] = $filter->getName();
            }
            foreach ($extension->getFunctions() as $function) {
                $functions[] = $function->getName();
            }
            foreach ($extension->getTests() as $test) {
                $tests[] = $test->getName();
            }
        }
        $policy = new SecurityPolicy(
            self::TAGS,
            array_values(array_diff(array_unique($filters), self::DENIED_FILTERS)),
            [],
            [],
            array_values(array_diff(array_unique($functions), self::DENIED_FUNCTIONS)),
            array_values(array_diff(array_unique($tests), self::DENIED_TESTS)),
        );
        $policy->setStrict(true);
        $twig->addExtension(new SandboxExtension($policy, true));
    }
}
