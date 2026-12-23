<?php

declare(strict_types=1);

namespace Cms\Sdk\Reference;

use Cms\Extension\Api\Capability;
use Cms\Extension\Api\Event\Events;
use Cms\Extension\Api\Event\Filters;
use Cms\Foundation\Version;

/**
 * Builds the API reference (ADR-037): static HTML pages, one per public
 * class or interface, plus pages for capabilities, events, filters and theme
 * hooks, with one stylesheet. No JavaScript and no external assets. In
 * English, like the other developer documents.
 *
 * @internal
 */
final readonly class ReferenceSite
{
    private const string STYLE = <<<'CSS'
        :root { color-scheme: light; --text: #1b1b1b; --muted: #555; --link: #0b4f9c; --line: #d0d4d9; --code: #f3f4f6; --focus: #b35c00; }
        * { box-sizing: border-box; }
        body { margin: 0; font: 1rem/1.6 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: var(--text); background: #fff; }
        a { color: var(--link); }
        a:focus-visible, summary:focus-visible { outline: 3px solid var(--focus); outline-offset: 2px; }
        .skip { position: absolute; left: -999px; top: 0; padding: .5rem 1rem; background: #fff; }
        .skip:focus { left: 1rem; z-index: 1; }
        header, footer { padding: 1rem 1.5rem; border-bottom: 1px solid var(--line); }
        footer { border-top: 1px solid var(--line); border-bottom: 0; color: var(--muted); font-size: .9rem; }
        header a { color: inherit; font-weight: 700; text-decoration: none; }
        .layout { display: flex; flex-wrap: wrap; }
        nav { flex: 0 0 18rem; padding: 1rem 1.5rem; border-inline-end: 1px solid var(--line); font-size: .9rem; }
        nav ul { list-style: none; margin: 0 0 1rem; padding: 0; }
        nav a { display: inline-block; min-height: 24px; padding: 2px 0; }
        nav h2 { font-size: .95rem; margin: 1rem 0 .25rem; }
        main { flex: 1 1 30rem; min-width: 0; padding: 1rem 2rem 3rem; max-width: 60rem; }
        h1 { font-size: 1.8rem; margin-top: .5rem; overflow-wrap: anywhere; }
        h2 { margin-top: 2rem; border-bottom: 1px solid var(--line); }
        h3 { margin-top: 1.5rem; font-size: 1.05rem; }
        code, pre { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .9em; }
        pre { background: var(--code); padding: .75rem 1rem; overflow-x: auto; white-space: pre-wrap; overflow-wrap: anywhere; }
        p code, td code, li code { background: var(--code); padding: 0 .2em; }
        table { border-collapse: collapse; width: 100%; }
        th, td { text-align: start; vertical-align: top; padding: .4rem .6rem; border-bottom: 1px solid var(--line); }
        .muted { color: var(--muted); }
        .tags { margin: .25rem 0 0; padding-inline-start: 1.25rem; color: var(--muted); }
        CSS;

    /** @var array<string, \ReflectionClass<object>> */
    private array $classes;

    public function __construct(PublicApi $api)
    {
        $classes = [];
        foreach ($api->classes() as $class) {
            $classes[$class->getName()] = $class;
        }
        $this->classes = $classes;
    }

    /**
     * Writes the site into $directory (created when missing).
     *
     * @return list<string> the files written
     */
    public function build(string $directory): array
    {
        if (!is_dir($directory) && !mkdir($directory, 0o775, true)) {
            throw new \RuntimeException(sprintf('Cannot create %s.', $directory));
        }
        $pages = [
            'style.css' => self::STYLE . "\n",
            'index.html' => $this->index(),
            'capabilities.html' => $this->capabilities(),
            'events.html' => $this->events(),
            'filters.html' => $this->filters(),
            'hooks.html' => $this->hooks(),
        ];
        foreach ($this->classes as $name => $class) {
            $pages[self::file($name)] = $this->classPage($class);
        }
        foreach ($pages as $file => $contents) {
            if (file_put_contents($directory . '/' . $file, $contents) === false) {
                throw new \RuntimeException(sprintf('Cannot write %s.', $file));
            }
        }
        $files = array_keys($pages);
        sort($files);

        return $files;
    }

    /** The page of a class: "Cms.Extension.Api.PluginContext.html". */
    public static function file(string $class): string
    {
        return str_replace('\\', '.', $class) . '.html';
    }

    private function index(): string
    {
        $body = '<h1>CMS plugin and theme API</h1>'
            . '<p>The public API of version ' . self::e(Version::CORE) . ': the classes and interfaces a plugin, a theme and a plugin\'s tests may use. '
            . 'Everything else in the CMS is internal and may change without notice. The guides are <code>docs/PLUGIN_DEVELOPMENT.md</code> and <code>docs/THEME_DEVELOPMENT.md</code>.</p>'
            . '<ul><li><a href="capabilities.html">Capabilities</a></li><li><a href="events.html">Events</a></li><li><a href="filters.html">Filters</a></li><li><a href="hooks.html">Theme hooks</a></li></ul>';
        foreach ($this->byNamespace() as $namespace => $classes) {
            $body .= '<h2 id="' . self::e(self::anchor($namespace)) . '"><code>' . self::e($namespace) . '</code></h2><table><thead><tr><th scope="col">Name</th><th scope="col">Summary</th></tr></thead><tbody>';
            foreach ($classes as $class) {
                $body .= '<tr><td><a href="' . self::e(self::file($class->getName())) . '"><code>' . self::e($class->getShortName()) . '</code></a> <span class="muted">' . self::e(PublicApi::kind($class)) . '</span></td><td>' . self::e(PublicApi::summary($class->getDocComment())) . '</td></tr>';
            }
            $body .= '</tbody></table>';
        }

        return $this->page('CMS API reference', $body);
    }

    /**
     * @param \ReflectionClass<object> $class
     */
    private function classPage(\ReflectionClass $class): string
    {
        $members = PublicApi::members($class);
        $body = '<p class="muted"><code>' . self::e($class->getNamespaceName()) . '</code></p>'
            . '<h1><code>' . self::e($class->getShortName()) . '</code></h1>'
            . '<pre><code>' . $this->linked(PublicApi::declaration($class)) . '</code></pre>'
            . $this->description($class->getDocComment());

        if ($members['constants'] !== []) {
            $body .= '<h2 id="constants">' . ($class->isEnum() ? 'Cases and constants' : 'Constants') . '</h2><table><thead><tr><th scope="col">Name</th><th scope="col">Value</th><th scope="col">Description</th></tr></thead><tbody>';
            foreach ($members['constants'] as $constant) {
                $value = $constant->isEnumCase() ? PublicApi::constant($constant) : PublicApi::value($constant->getValue());
                $body .= '<tr id="' . self::e('const-' . $constant->getName()) . '"><td><code>' . self::e($constant->getName()) . '</code></td><td><code>' . self::e($value) . '</code></td><td>' . self::e(implode(' ', PublicApi::description($constant->getDocComment()))) . '</td></tr>';
            }
            $body .= '</tbody></table>';
        }

        $properties = array_values(array_filter($members['properties'], static fn(\ReflectionProperty $p): bool => !$p->isPromoted()));
        if ($properties !== []) {
            $body .= '<h2 id="properties">Properties</h2><ul>';
            foreach ($properties as $property) {
                $body .= '<li><code>' . $this->linked(PublicApi::property($property)) . '</code> ' . self::e(PublicApi::summary($property->getDocComment())) . '</li>';
            }
            $body .= '</ul>';
        }

        if ($members['methods'] !== []) {
            $body .= '<h2 id="methods">Methods</h2>';
            foreach ($members['methods'] as $method) {
                $body .= '<h3 id="' . self::e('method-' . $method->getName()) . '"><code>' . self::e($method->getName()) . '()</code></h3>'
                    . '<pre><code>' . $this->linked(PublicApi::method($method)) . '</code></pre>'
                    . $this->description($this->documentation($method));
            }
        }

        return $this->page($class->getShortName() . ' – CMS API reference', $body);
    }

    private function capabilities(): string
    {
        $class = new \ReflectionClass(Capability::class);
        $body = '<h1>Capabilities</h1><p>A plugin requests capabilities in <code>plugin.json</code> (<code>permissions</code>); an administrator grants them as a whole at activation. A method that needs a capability the plugin does not hold throws <a href="' . self::e(self::file(\Cms\Extension\Api\CapabilityNotGrantedException::class)) . '"><code>CapabilityNotGrantedException</code></a>. They are API boundaries and a review aid, not a sandbox.</p>'
            . '<table><thead><tr><th scope="col">Capability</th><th scope="col">Constant</th><th scope="col">Grants</th></tr></thead><tbody>';
        foreach ($class->getReflectionConstants() as $constant) {
            $value = $constant->getValue();
            if (!is_string($value) || !in_array($value, Capability::AVAILABLE, true)) {
                continue;
            }
            $body .= '<tr><td><code>' . self::e($value) . '</code></td><td><code>Capability::' . self::e($constant->getName()) . '</code></td><td>' . self::e(implode(' ', PublicApi::description($constant->getDocComment()))) . '</td></tr>';
        }
        $body .= '</tbody></table><p>Documented for a later version and refused today: ' . implode(', ', array_map(static fn(string $c): string => '<code>' . self::e($c) . '</code>', Capability::NOT_YET_AVAILABLE)) . '.</p>';

        return $this->page('Capabilities – CMS API reference', $body);
    }

    private function events(): string
    {
        $body = '<h1>Events</h1><p>A plugin listens with <code>PluginRegistrar::listen()</code>; the listener receives a <a href="' . self::e(self::file(\Cms\Extension\Api\Event\PluginEvent::class)) . '"><code>PluginEvent</code></a> after the core has made the change. A listener that throws is logged and does not stop the request or other listeners.</p>'
            . $this->constantTable(Events::class, Events::ALL, 'Event', 'Payload keys');

        return $this->page('Events – CMS API reference', $body);
    }

    private function filters(): string
    {
        $body = '<h1>Filters</h1><p>A plugin changes a value with <code>PluginRegistrar::filter()</code>: the handler receives the value and returns the new one. Filters with a higher priority run first; a filter that throws is skipped (the value passes through unchanged) and logged.</p>'
            . $this->constantTable(Filters::class, Filters::ALL, 'Filter', 'Value and arguments');

        return $this->page('Filters – CMS API reference', $body);
    }

    private function hooks(): string
    {
        $body = '<h1>Theme hooks</h1><p>A theme calls <code>{{ hook(\'head\') }}</code> and <code>{{ hook(\'body_end\') }}</code>; a plugin adds HTML there with <code>PluginRegistrar::hook()</code>. The handler receives the theme\'s variables plus <code>language</code>, and its output is trusted HTML, so the plugin escapes what it prints and links to its published assets rather than printing inline scripts or styles, which the Content Security Policy blocks.</p>'
            . $this->constantTable(Filters::class, Filters::HOOKS, 'Hook', 'Where');

        return $this->page('Theme hooks – CMS API reference', $body);
    }

    /**
     * @param class-string $class
     * @param list<string> $values
     */
    private function constantTable(string $class, array $values, string $heading, string $detail): string
    {
        $table = '<table><thead><tr><th scope="col">' . self::e($heading) . '</th><th scope="col">Constant</th><th scope="col">' . self::e($detail) . '</th></tr></thead><tbody>';
        foreach ((new \ReflectionClass($class))->getReflectionConstants() as $constant) {
            $value = $constant->getValue();
            if (!is_string($value) || !in_array($value, $values, true)) {
                continue;
            }
            $text = implode(' ', PublicApi::description($constant->getDocComment()));
            $table .= '<tr><td><code>' . self::e($value) . '</code></td><td><code>' . self::e((new \ReflectionClass($class))->getShortName() . '::' . $constant->getName()) . '</code></td><td>' . ($text !== '' ? self::e($text) : '<span class="muted">See the guide.</span>') . '</td></tr>';
        }

        return $table . '</tbody></table>';
    }

    /** A method's own docblock, or the one it implements or overrides. */
    private function documentation(\ReflectionMethod $method): string|false
    {
        if (PublicApi::summary($method->getDocComment()) !== '') {
            return $method->getDocComment();
        }
        $class = $method->getDeclaringClass();
        $ancestors = $class->getInterfaces();
        for ($parent = $class->getParentClass(); $parent !== false; $parent = $parent->getParentClass()) {
            $ancestors[] = $parent;
        }
        foreach ($ancestors as $ancestor) {
            if ($ancestor->hasMethod($method->getName())) {
                $doc = $ancestor->getMethod($method->getName())->getDocComment();
                if (PublicApi::summary($doc) !== '') {
                    return $doc;
                }
            }
        }

        return $method->getDocComment();
    }

    private function description(string|false $doc): string
    {
        $html = '';
        foreach (PublicApi::description($doc) as $paragraph) {
            $html .= str_starts_with($paragraph, '    ') || str_contains($paragraph, "\n    ")
                ? '<pre><code>' . self::e(self::dedent($paragraph)) . '</code></pre>'
                : '<p>' . self::inline(str_replace("\n", ' ', $paragraph)) . '</p>';
        }
        $tags = self::tags($doc);
        if ($tags !== []) {
            $html .= '<ul class="tags">';
            foreach ($tags as $tag) {
                $html .= '<li><code>' . self::e($tag) . '</code></li>';
            }
            $html .= '</ul>';
        }

        return $html;
    }

    /**
     * The @param, @return and @throws lines of a docblock, joined across lines.
     *
     * @return list<string>
     */
    private static function tags(string|false $doc): array
    {
        if ($doc === false) {
            return [];
        }
        $tags = [];
        foreach (preg_split('/\R/', $doc) ?: [] as $line) {
            $line = trim((string) preg_replace('#^\s*(/\*\*|\*/|\*)?\s?#', '', $line));
            $line = trim((string) preg_replace('#\*/$#D', '', $line));
            if (preg_match('/^@(param|return|throws|var)\b/', $line) === 1) {
                $tags[] = $line;
            } elseif ($tags !== [] && $line !== '' && !str_starts_with($line, '@')) {
                $tags[count($tags) - 1] .= ' ' . $line;
            } elseif (str_starts_with($line, '@')) {
                $tags[] = '';
            }
        }

        return array_values(array_filter($tags, static fn(string $t): bool => $t !== ''));
    }

    private static function dedent(string $text): string
    {
        $lines = explode("\n", $text);
        $indent = min(array_map(static fn(string $l): int => strlen($l) - strlen(ltrim($l)), array_filter($lines, static fn(string $l): bool => trim($l) !== '')) ?: [0]);

        return implode("\n", array_map(static fn(string $l): string => substr($l, $indent), $lines));
    }

    /** Escapes a paragraph and turns `code` spans into <code>. */
    private static function inline(string $text): string
    {
        return (string) preg_replace('/`([^`]+)`/', '<code>$1</code>', self::e($text));
    }

    /** Escapes a signature and links the public classes it names. */
    private function linked(string $signature): string
    {
        $html = self::e($signature);

        return (string) preg_replace_callback('/(?<![\w\\\\])((?:[A-Z][A-Za-z0-9_]*\\\\)+[A-Z][A-Za-z0-9_]*)/', function (array $m): string {
            return isset($this->classes[$m[1]]) ? '<a href="' . self::e(self::file($m[1])) . '">' . $m[1] . '</a>' : $m[1];
        }, $html);
    }

    /**
     * @return array<string, list<\ReflectionClass<object>>>
     */
    private function byNamespace(): array
    {
        $groups = [];
        foreach ($this->classes as $class) {
            $groups[$class->getNamespaceName()][] = $class;
        }
        ksort($groups);

        return $groups;
    }

    private function page(string $title, string $body): string
    {
        $nav = '<nav aria-label="API"><ul><li><a href="index.html">Overview</a></li><li><a href="capabilities.html">Capabilities</a></li><li><a href="events.html">Events</a></li><li><a href="filters.html">Filters</a></li><li><a href="hooks.html">Theme hooks</a></li></ul>';
        foreach ($this->byNamespace() as $namespace => $classes) {
            $nav .= '<h2>' . self::e($namespace) . '</h2><ul>';
            foreach ($classes as $class) {
                $nav .= '<li><a href="' . self::e(self::file($class->getName())) . '">' . self::e($class->getShortName()) . '</a></li>';
            }
            $nav .= '</ul>';
        }
        $nav .= '</nav>';

        return '<!DOCTYPE html>' . "\n"
            . '<html lang="en" dir="ltr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . self::e($title) . '</title><link rel="stylesheet" href="style.css"></head><body>'
            . '<a class="skip" href="#main">Skip to content</a>'
            . '<header><a href="index.html">CMS API reference</a> <span class="muted">' . self::e(Version::CORE) . '</span></header>'
            . '<div class="layout">' . $nav . '<main id="main">' . $body . '</main></div>'
            . '<footer>Generated from the code by <code>php tools/sdk/api-reference.php</code>.</footer>'
            . "</body></html>\n";
    }

    private static function anchor(string $text): string
    {
        return strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', $text));
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
