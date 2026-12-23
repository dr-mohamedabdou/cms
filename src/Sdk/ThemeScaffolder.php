<?php

declare(strict_types=1);

namespace Cms\Sdk;

use Cms\Foundation\Paths;
use Cms\Foundation\Version;
use Cms\Theme\ManifestValidator;

/**
 * Writes a new theme (make:theme, ADR-037). A child theme names its parent,
 * overrides the front-page template with a copy of the parent's and inherits
 * everything else. A standalone theme is a copy of a theme (the default one
 * unless told otherwise) under a new slug and name. Either is a work derived
 * from its source, so it keeps the source's licence. Themes contain no PHP.
 *
 * @internal
 */
final readonly class ThemeScaffolder
{
    /** Files of a theme that a standalone copy leaves out. */
    private const array SKIPPED = ['.git', 'node_modules', 'theme.json'];

    public function __construct(private Paths $paths) {}

    /**
     * @return array{files: list<string>, license: string}
     */
    public function create(string $slug, string $name, string $nameAr, string $from = 'default', bool $standalone = false, string $author = ''): array
    {
        if (preg_match('/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D', $slug) !== 1 || strlen($slug) < 3 || strlen($slug) > 64) {
            throw new ScaffoldException(sprintf('"%s" is not a valid theme slug: use 3 to 64 lower-case letters, digits and single hyphens, starting with a letter.', $slug));
        }
        $name = Names::text($name);
        $nameAr = Names::text($nameAr === '' ? $name : $nameAr);
        $author = Names::text($author, 191);
        if ($name === '') {
            throw new ScaffoldException('Give the theme a name (--name).');
        }
        $directory = $this->paths->extensions('themes/' . $slug);
        if (file_exists($directory)) {
            throw new ScaffoldException(sprintf('extensions/themes/%s exists already; nothing was written.', $slug));
        }
        $source = $this->paths->extensions('themes/' . $from);
        $loaded = ManifestValidator::load($source);
        $parent = $loaded['manifest'];
        if ($parent === null || $from === $slug) {
            throw new ScaffoldException(sprintf('The theme "%s" to start from is missing or not valid.', $from));
        }
        if ($standalone && $parent->parent !== null) {
            throw new ScaffoldException(sprintf('"%s" is itself a child theme; copy its parent "%s" instead.', $from, $parent->parent));
        }
        $data = json_decode((string) file_get_contents($source . '/theme.json'), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new ScaffoldException(sprintf('The theme "%s" has no readable manifest.', $from));
        }

        $manifest = [
            'slug' => $slug,
            'name' => ['en' => $name, 'ar' => $nameAr],
            'version' => '0.1.0',
            'requires' => ['cms' => '^' . self::minor(Version::CORE)],
        ];
        if (!$standalone) {
            $manifest['parent'] = $from;
        }
        $license = $parent->license !== '' ? $parent->license : 'proprietary';
        $manifest['license'] = $license;
        if ($author !== '') {
            $manifest['author'] = ['name' => $author];
        }
        $scaffold = new Scaffold($directory);
        if ($standalone) {
            // Everything the source declares, under the new identity.
            foreach ($data as $key => $value) {
                if (!in_array($key, ['slug', 'name', 'description', 'version', 'requires', 'parent', 'license', 'author', '$schema'], true)) {
                    $manifest[$key] = $value;
                }
            }
            $this->copyTree($scaffold, $source, '');
        } else {
            $home = is_file($source . '/templates/home.html.twig') ? 'home.html.twig' : (is_file($source . '/templates/content.html.twig') ? 'content.html.twig' : null);
            if ($home !== null) {
                $scaffold->create('templates/' . $home, sprintf("{#- Overrides the %s theme's %s: this copy is used instead of the parent's. Every\n    template this theme does not have comes from the parent. -#}\n", $from, $home) . self::withoutLeadingComment((string) file_get_contents($source . '/templates/' . $home)));
            }
            $scaffold->create('lang/en.json', "{}\n");
            $scaffold->create('lang/ar.json', "{}\n");
        }
        $scaffold->create('theme.json', Names::json($manifest));
        $scaffold->create('README.md', $this->readme($slug, $name, $from, $standalone, $license));

        return ['files' => $scaffold->write(), 'license' => $license];
    }

    private static function minor(string $version): string
    {
        return preg_match('/^(\d+)\.(\d+)/', $version, $m) === 1 ? $m[1] . '.' . $m[2] : '0.1';
    }

    private static function withoutLeadingComment(string $template): string
    {
        return (string) preg_replace('/^\{#-?.*?-?#\}\s*/s', '', $template, 1);
    }

    private function copyTree(Scaffold $scaffold, string $root, string $relative): void
    {
        $directory = $relative === '' ? $root : $root . '/' . $relative;
        foreach (scandir($directory) ?: [] as $name) {
            if ($name === '.' || $name === '..' || ($relative === '' && in_array($name, self::SKIPPED, true))) {
                continue;
            }
            $path = $directory . '/' . $name;
            $target = $relative === '' ? $name : $relative . '/' . $name;
            if (is_link($path)) {
                continue;
            }
            if (is_dir($path)) {
                $this->copyTree($scaffold, $root, $target);
            } elseif (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'php') {
                $scaffold->create($target, (string) file_get_contents($path));
            }
        }
    }

    private function readme(string $slug, string $name, string $from, bool $standalone, string $license): string
    {
        $origin = $standalone
            ? sprintf('It started as a copy of the `%s` theme, so it is a derived work under the same licence (`%s`).', $from, $license)
            : sprintf('It is a child of the `%s` theme: every template, asset, translation and setting it does not have comes from the parent. `templates/` holds a copy of the parent\'s front-page template to change; a copied template is a derived work, so the theme keeps the parent\'s licence (`%s`).', $from, $license);

        return <<<MD
            # {$name}

            A theme made with `php bin/cms make:theme`. {$origin}

            See `docs/THEME_DEVELOPMENT.md` for the manifest, the template hierarchy, the functions templates may use and the accessibility and security rules. Themes contain no PHP.

            - `theme.json`: the manifest.
            - `templates/`: Twig templates. A template here replaces the one of the same name in the parent.
            - `lang/en.json` and `lang/ar.json`: the theme's strings, with the same keys in both.

            Activate it under *Appearance → Themes*, or test it in a development checkout of the CMS.

            MD;
    }
}
