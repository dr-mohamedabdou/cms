<?php

declare(strict_types=1);

namespace Cms\StarterPack;

use Cms\Extension\ExtensionException;
use Cms\Foundation\Paths;
use Cms\Foundation\Version;
use Cms\Foundation\VersionConstraint;

/**
 * Reads and checks starter packs (PLUGIN_DEVELOPMENT.md §9). A pack is JSON
 * and images only: every file it names must be a regular file inside the
 * pack's folder, every key unique, and every `{"$ref": "key"}` must point to
 * an entry defined before it. Nothing is created here; the services that
 * PackApplier calls validate the values themselves.
 *
 * @internal
 */
final readonly class PackLoader
{
    public const string SLUG = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D';
    public const int MAX_SLUG = 64;
    public const int MAX_MANIFEST_BYTES = 65536;
    public const int MAX_FILE_BYTES = 1048576;
    public const int MAX_MEDIA_BYTES = 5242880;
    public const int MAX_ENTRIES = 1000;
    public const int MAX_MENU_DEPTH = 3;

    private const string KEY = '/^[a-z][a-z0-9_-]*(?::[a-z0-9_-]+)*$/D';
    private const string LANGUAGE = '/^[a-z]{2,3}$/D';
    private const string PATH = '/^[a-z0-9][a-z0-9_.-]*(?:\/[a-z0-9][a-z0-9_.-]*)*$/D';
    private const string MENU_KEY = '/^[a-z][a-z0-9_]{0,63}$/D';
    private const array MEDIA_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp', 'gif'];
    private const array TOP_LEVEL = ['$schema', 'slug', 'name', 'description', 'version', 'requires', 'theme', 'plugins', 'languages', 'content_types', 'taxonomies', 'field_groups', 'terms', 'media', 'content', 'sample_content', 'menus', 'regions', 'reading'];
    private const array ITEM_KEYS = ['key', 'type', 'plugin', 'parent', 'menu_order', 'template', 'status', 'terms', 'translations'];
    private const array TRANSLATION_KEYS = ['title', 'slug', 'excerpt', 'blocks', 'fields', 'seo'];
    private const array MENU_ITEM_TYPES = ['content', 'term', 'archive', 'url', 'label'];

    public function __construct(private Paths $paths) {}

    /**
     * Slugs of the folders in extensions/starter-packs that hold a pack.json.
     *
     * @return list<string>
     */
    public function slugs(): array
    {
        $slugs = [];
        foreach (glob($this->paths->extensions('starter-packs/*/pack.json')) ?: [] as $file) {
            $slug = basename(dirname($file));
            if (preg_match(self::SLUG, $slug) === 1 && strlen($slug) <= self::MAX_SLUG && !is_link(dirname($file))) {
                $slugs[] = $slug;
            }
        }
        sort($slugs);

        return $slugs;
    }

    /**
     * @throws ExtensionException
     */
    public function load(string $slug): Pack
    {
        if (preg_match(self::SLUG, $slug) !== 1 || strlen($slug) > self::MAX_SLUG) {
            throw new ExtensionException('packs.error.missing', ['pack' => $slug]);
        }
        $directory = $this->paths->extensions('starter-packs/' . $slug);
        $root = realpath($directory);
        if ($root === false || is_link($directory) || !is_file($root . '/pack.json')) {
            throw new ExtensionException('packs.error.missing', ['pack' => $slug]);
        }
        $data = $this->json($root, 'pack.json', self::MAX_MANIFEST_BYTES);
        if (array_is_list($data)) {
            throw new ExtensionException('packs.error.manifest', ['file' => 'pack.json']);
        }
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::TOP_LEVEL, true)) {
                throw new ExtensionException('packs.error.unknown_key', ['key' => (string) $key]);
            }
        }
        if (($data['slug'] ?? null) !== $slug) {
            throw new ExtensionException('packs.error.field', ['field' => 'slug']);
        }
        $version = $data['version'] ?? null;
        if (!is_string($version) || preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/D', $version) !== 1) {
            throw new ExtensionException('packs.error.field', ['field' => 'version']);
        }
        $requires = $this->map($data['requires'] ?? [], 'requires');
        $constraint = $requires['cms'] ?? '*';
        if (!is_string($constraint) || !VersionConstraint::isValid($constraint)) {
            throw new ExtensionException('packs.error.field', ['field' => 'requires.cms']);
        }
        if (!VersionConstraint::satisfies($constraint, Version::CORE)) {
            throw new ExtensionException('packs.error.requires', ['constraint' => $constraint, 'version' => Version::CORE]);
        }
        $name = $this->texts($data['name'] ?? null, 'name', 100, true);
        $description = $this->texts($data['description'] ?? [], 'description', 500, false);
        [$languages, $default] = $this->languages($data['languages'] ?? null);

        $state = new PackState($languages);
        $types = $this->entries($this->file($root, $data, 'content_types'), 'content_types');
        $taxonomies = $this->entries($this->file($root, $data, 'taxonomies'), 'taxonomies');
        $fieldGroups = $this->entries($this->file($root, $data, 'field_groups'), 'field_groups');
        $terms = $this->terms($this->file($root, $data, 'terms'), $state);
        $media = $this->media($root, $this->file($root, $data, 'media'), $state);
        $content = $this->content($root, $data, 'content', $state);
        $samples = $this->content($root, $data, 'sample_content', $state);
        $menus = $this->menus($this->file($root, $data, 'menus'), $state);
        $regions = $this->regions($this->file($root, $data, 'regions'), $state);
        $reading = $this->reading($data['reading'] ?? [], $state);

        return new Pack(
            slug: $slug,
            version: $version,
            path: $root,
            name: $name,
            description: $description,
            languages: $languages,
            defaultLanguage: $default,
            theme: $this->theme($data['theme'] ?? []),
            requiredPlugins: $this->slugList($this->map($data['plugins'] ?? [], 'plugins')['required'] ?? [], 'plugins.required'),
            recommendedPlugins: $this->slugList($this->map($data['plugins'] ?? [], 'plugins')['recommended'] ?? [], 'plugins.recommended'),
            types: $types,
            taxonomies: $taxonomies,
            fieldGroups: $fieldGroups,
            terms: $terms,
            media: $media,
            content: $content,
            samples: $samples,
            menus: $menus,
            regions: $regions,
            reading: $reading,
        );
    }

    /**
     * @return array<mixed>
     *
     * @throws ExtensionException
     */
    private function json(string $root, string $relative, int $maxBytes): array
    {
        $file = $this->safePath($root, $relative);
        if (filesize($file) > $maxBytes) {
            throw new ExtensionException('packs.error.too_large', ['file' => $relative]);
        }
        $data = json_decode((string) file_get_contents($file), true, 64);
        if (!is_array($data)) {
            throw new ExtensionException('packs.error.manifest', ['file' => $relative]);
        }

        return $data;
    }

    /**
     * A regular file named by a relative path, inside the pack.
     *
     * @throws ExtensionException
     */
    private function safePath(string $root, string $relative): string
    {
        if (preg_match(self::PATH, $relative) !== 1 || strlen($relative) > 191) {
            throw new ExtensionException('packs.error.file', ['file' => $relative]);
        }
        $path = $root . '/' . $relative;
        $real = realpath($path);
        if ($real === false || is_link($path) || !is_file($real) || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            throw new ExtensionException('packs.error.file', ['file' => $relative]);
        }

        return $real;
    }

    /**
     * The data of an optional section file named in pack.json.
     *
     * @param array<mixed> $data
     *
     * @return array<mixed>
     *
     * @throws ExtensionException
     */
    private function file(string $root, array $data, string $section): array
    {
        if (!array_key_exists($section, $data)) {
            return [];
        }
        if (!is_string($data[$section])) {
            throw new ExtensionException('packs.error.field', ['field' => $section]);
        }

        return $this->json($root, $data[$section], self::MAX_FILE_BYTES);
    }

    /**
     * @return array<mixed>
     *
     * @throws ExtensionException
     */
    private function map(mixed $value, string $field): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new ExtensionException('packs.error.field', ['field' => $field]);
        }

        return $value;
    }

    /**
     * @return array<string, string>
     *
     * @throws ExtensionException
     */
    private function texts(mixed $value, string $field, int $max, bool $required): array
    {
        $texts = [];
        foreach ($this->map($value ?? [], $field) as $language => $text) {
            if (!is_string($language) || preg_match(self::LANGUAGE, $language) !== 1 || !is_string($text) || mb_strlen($text) > $max) {
                throw new ExtensionException('packs.error.field', ['field' => $field]);
            }
            $texts[$language] = $text;
        }
        if ($required && $texts === []) {
            throw new ExtensionException('packs.error.field', ['field' => $field]);
        }

        return $texts;
    }

    /**
     * @return array{0: non-empty-list<string>, 1: string}
     *
     * @throws ExtensionException
     */
    private function languages(mixed $value): array
    {
        $value = $this->map($value ?? [], 'languages');
        $enabled = $value['enabled'] ?? null;
        $default = $value['default'] ?? null;
        if (!is_array($enabled) || $enabled === [] || !array_is_list($enabled) || count($enabled) > 10) {
            throw new ExtensionException('packs.error.field', ['field' => 'languages.enabled']);
        }
        $codes = [];
        foreach ($enabled as $code) {
            if (!is_string($code) || preg_match(self::LANGUAGE, $code) !== 1 || in_array($code, $codes, true)) {
                throw new ExtensionException('packs.error.field', ['field' => 'languages.enabled']);
            }
            $codes[] = $code;
        }
        if (!is_string($default) || !in_array($default, $codes, true)) {
            throw new ExtensionException('packs.error.field', ['field' => 'languages.default']);
        }
        $ordered = [$default, ...array_values(array_diff($codes, [$default]))];

        return [$ordered, $default];
    }

    /**
     * @return array{slug: string, required: bool, fallback: string}
     *
     * @throws ExtensionException
     */
    private function theme(mixed $value): array
    {
        $value = $this->map($value, 'theme');
        $slug = $value['slug'] ?? '';
        $fallback = $value['fallback'] ?? '';
        $required = $value['required'] ?? false;
        foreach (['slug' => $slug, 'fallback' => $fallback] as $field => $text) {
            if (!is_string($text) || ($text !== '' && (preg_match(self::SLUG, $text) !== 1 || strlen($text) > 96))) {
                throw new ExtensionException('packs.error.field', ['field' => 'theme.' . $field]);
            }
        }
        if (!is_bool($required) || !is_string($slug) || !is_string($fallback)) {
            throw new ExtensionException('packs.error.field', ['field' => 'theme.required']);
        }

        return ['slug' => $slug, 'required' => $required, 'fallback' => $fallback];
    }

    /**
     * @return list<string>
     *
     * @throws ExtensionException
     */
    private function slugList(mixed $value, string $field): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 50) {
            throw new ExtensionException('packs.error.field', ['field' => $field]);
        }
        $slugs = [];
        foreach ($value as $slug) {
            if (!is_string($slug) || preg_match(self::SLUG, $slug) !== 1 || strlen($slug) > 96) {
                throw new ExtensionException('packs.error.field', ['field' => $field]);
            }
            $slugs[] = $slug;
        }

        return array_values(array_unique($slugs));
    }

    /**
     * A list of objects, passed to a schema service as they are.
     *
     * @param array<mixed> $data
     *
     * @return list<array<string, mixed>>
     *
     * @throws ExtensionException
     */
    private function entries(array $data, string $section): array
    {
        if (!array_is_list($data) || count($data) > self::MAX_ENTRIES) {
            throw new ExtensionException('packs.error.field', ['field' => $section]);
        }
        $entries = [];
        foreach ($data as $index => $entry) {
            if (!is_array($entry) || array_is_list($entry)) {
                throw new ExtensionException('packs.error.field', ['field' => $section . '.' . $index]);
            }
            /** @var array<string, mixed> $entry */
            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * @param array<mixed> $data taxonomy key => entries
     *
     * @return array<string, list<array<string, mixed>>>
     *
     * @throws ExtensionException
     */
    private function terms(array $data, PackState $state): array
    {
        if ($data !== [] && array_is_list($data)) {
            throw new ExtensionException('packs.error.field', ['field' => 'terms']);
        }
        $terms = [];
        foreach ($data as $taxonomy => $entries) {
            if (!is_string($taxonomy) || preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $taxonomy) !== 1 || !is_array($entries)) {
                throw new ExtensionException('packs.error.field', ['field' => 'terms']);
            }
            $terms[$taxonomy] = [];
            foreach ($this->entries($entries, 'terms.' . $taxonomy) as $entry) {
                $this->allowKeys($entry, ['key', 'plugin', 'parent', 'translations'], 'terms.' . $taxonomy);
                $plugin = $this->plugin($entry);
                // A term created only with a plugin (ADR-040) is skipped with it; only that plugin's entries may use it.
                $key = $this->defineKey($entry['key'] ?? null, $plugin === null ? PackState::TERM : PackState::OPTIONAL_TERM, $state, $plugin);
                if (array_key_exists('parent', $entry)) {
                    $state->requireRef($entry['parent'], $key, PackState::TERM, $plugin);
                }
                $this->translations($entry, $key, ['name', 'slug', 'description'], $state, $plugin);
                $terms[$taxonomy][] = $entry;
            }
        }

        return $terms;
    }

    /**
     * @param array<mixed> $data
     *
     * @return list<array{key: string, file: string, alt: array<string, string>}>
     *
     * @throws ExtensionException
     */
    private function media(string $root, array $data, PackState $state): array
    {
        $media = [];
        foreach ($this->entries($data, 'media') as $entry) {
            $this->allowKeys($entry, ['key', 'file', 'alt'], 'media');
            $key = $this->defineKey($entry['key'] ?? null, PackState::MEDIA, $state);
            $file = $entry['file'] ?? null;
            if (!is_string($file) || !in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::MEDIA_EXTENSIONS, true)) {
                throw new ExtensionException('packs.error.file', ['file' => is_string($file) ? $file : $key]);
            }
            $path = $this->safePath($root, $file);
            if (filesize($path) > self::MAX_MEDIA_BYTES) {
                throw new ExtensionException('packs.error.too_large', ['file' => $file]);
            }
            $media[] = ['key' => $key, 'file' => $path, 'alt' => $this->texts($entry['alt'] ?? [], 'media.alt', 255, false)];
        }

        return $media;
    }

    /**
     * @param array<mixed> $data
     *
     * @return list<array<string, mixed>>
     *
     * @throws ExtensionException
     */
    private function content(string $root, array $data, string $section, PackState $state): array
    {
        $files = $data[$section] ?? [];
        if (!is_array($files) || !array_is_list($files) || count($files) > 50) {
            throw new ExtensionException('packs.error.field', ['field' => $section]);
        }
        $items = [];
        foreach ($files as $file) {
            if (!is_string($file)) {
                throw new ExtensionException('packs.error.field', ['field' => $section]);
            }
            foreach ($this->entries($this->json($root, $file, self::MAX_FILE_BYTES), $file) as $entry) {
                $this->allowKeys($entry, self::ITEM_KEYS, $file);
                $plugin = $this->plugin($entry);
                // Content shown only with a plugin may be skipped, so only entries of the same plugin may refer to it.
                $key = $this->defineKey($entry['key'] ?? null, $plugin === null ? PackState::CONTENT : PackState::OPTIONAL, $state, $plugin);
                if (!is_string($entry['type'] ?? null) || preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $entry['type']) !== 1) {
                    throw new ExtensionException('packs.error.entry', ['key' => $key, 'field' => 'type']);
                }
                if (!in_array($entry['status'] ?? 'published', ['published', 'draft'], true)) {
                    throw new ExtensionException('packs.error.entry', ['key' => $key, 'field' => 'status']);
                }
                if (array_key_exists('parent', $entry)) {
                    $state->requireRef($entry['parent'], $key, PackState::CONTENT, $plugin);
                }
                $terms = $entry['terms'] ?? [];
                if (!is_array($terms) || ($terms !== [] && array_is_list($terms))) {
                    throw new ExtensionException('packs.error.entry', ['key' => $key, 'field' => 'terms']);
                }
                foreach ($terms as $refs) {
                    if (!is_array($refs) || !array_is_list($refs)) {
                        throw new ExtensionException('packs.error.entry', ['key' => $key, 'field' => 'terms']);
                    }
                    foreach ($refs as $ref) {
                        $state->requireRef($ref, $key, PackState::TERM, $plugin);
                    }
                }
                $this->translations($entry, $key, self::TRANSLATION_KEYS, $state, $plugin);
                $items[] = $entry;
                if (count($items) > self::MAX_ENTRIES) {
                    throw new ExtensionException('packs.error.field', ['field' => $section]);
                }
            }
        }

        return $items;
    }

    /**
     * Checks an entry's translations: languages of the pack, allowed
     * properties, and references to earlier entries.
     *
     * @param array<string, mixed> $entry
     * @param list<string> $allowed
     *
     * @throws ExtensionException
     */
    private function translations(array $entry, string $key, array $allowed, PackState $state, ?string $plugin = null): void
    {
        $translations = $entry['translations'] ?? null;
        if (!is_array($translations) || $translations === [] || array_is_list($translations)) {
            throw new ExtensionException('packs.error.entry', ['key' => $key, 'field' => 'translations']);
        }
        foreach ($translations as $language => $values) {
            if (!is_string($language) || !in_array($language, $state->languages, true)) {
                throw new ExtensionException('packs.error.language', ['key' => $key, 'language' => (string) $language]);
            }
            if (!is_array($values) || ($values !== [] && array_is_list($values))) {
                throw new ExtensionException('packs.error.entry', ['key' => $key, 'field' => 'translations.' . $language]);
            }
            $this->allowKeys($values, $allowed, $key . '.' . $language);
            $state->checkRefs($values, $key, 0, $plugin);
        }
    }

    /**
     * @param array<mixed> $data
     *
     * @return list<array<string, mixed>>
     *
     * @throws ExtensionException
     */
    private function menus(array $data, PackState $state): array
    {
        $menus = [];
        $keys = [];
        foreach ($this->entries($data, 'menus') as $menu) {
            $this->allowKeys($menu, ['key', 'location', 'name', 'items'], 'menus');
            $key = $menu['key'] ?? null;
            if (!is_string($key) || preg_match(self::MENU_KEY, $key) !== 1 || isset($keys[$key])) {
                throw new ExtensionException('packs.error.key', ['key' => is_string($key) ? $key : '']);
            }
            $keys[$key] = true;
            $location = $menu['location'] ?? '';
            if (!is_string($location) || ($location !== '' && preg_match(self::MENU_KEY, $location) !== 1)) {
                throw new ExtensionException('packs.error.entry', ['key' => $key, 'field' => 'location']);
            }
            $names = $this->texts($menu['name'] ?? null, 'menus.' . $key . '.name', 100, true);
            foreach (array_keys($names) as $language) {
                if (!in_array($language, $state->languages, true)) {
                    throw new ExtensionException('packs.error.language', ['key' => $key, 'language' => $language]);
                }
            }
            $this->menuItems($menu['items'] ?? [], $key, 1, $state);
            $menus[] = $menu;
        }

        return $menus;
    }

    /**
     * @throws ExtensionException
     */
    private function menuItems(mixed $items, string $menu, int $depth, PackState $state, ?string $inherited = null): void
    {
        if (!is_array($items) || !array_is_list($items) || count($items) > 100 || $depth > self::MAX_MENU_DEPTH) {
            throw new ExtensionException('packs.error.entry', ['key' => $menu, 'field' => 'items']);
        }
        foreach ($items as $item) {
            if (!is_array($item) || array_is_list($item)) {
                throw new ExtensionException('packs.error.entry', ['key' => $menu, 'field' => 'items']);
            }
            $this->allowKeys($item, ['type', 'plugin', 'target', 'url', 'label', 'children'], $menu);
            // An item shown only with a plugin (and its children) may link to that plugin's entries.
            $plugin = $this->plugin($item) ?? $inherited;
            $type = $item['type'] ?? null;
            if (!is_string($type) || !in_array($type, self::MENU_ITEM_TYPES, true)) {
                throw new ExtensionException('packs.error.entry', ['key' => $menu, 'field' => 'items.type']);
            }
            match ($type) {
                'content' => $state->requireRef($item['target'] ?? null, $menu, PackState::CONTENT, $plugin),
                'term' => $state->requireRef($item['target'] ?? null, $menu, PackState::TERM, $plugin),
                'archive' => is_string($item['target'] ?? null) ? null : throw new ExtensionException('packs.error.entry', ['key' => $menu, 'field' => 'items.target']),
                default => null,
            };
            foreach (['url', 'label'] as $field) {
                if (array_key_exists($field, $item) && !is_string($item[$field])) {
                    $this->texts($item[$field], 'menus.' . $menu . '.' . $field, 255, false);
                }
            }
            if (array_key_exists('children', $item)) {
                $this->menuItems($item['children'], $menu, $depth + 1, $state, $plugin);
            }
        }
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<string, array<string, list<mixed>>>
     *
     * @throws ExtensionException
     */
    private function regions(array $data, PackState $state): array
    {
        if ($data !== [] && array_is_list($data)) {
            throw new ExtensionException('packs.error.field', ['field' => 'regions']);
        }
        $regions = [];
        foreach ($data as $region => $languages) {
            if (!is_string($region) || preg_match(self::MENU_KEY, $region) !== 1 || !is_array($languages)) {
                throw new ExtensionException('packs.error.field', ['field' => 'regions']);
            }
            foreach ($languages as $language => $blocks) {
                if (!is_string($language) || !in_array($language, $state->languages, true)) {
                    throw new ExtensionException('packs.error.language', ['key' => $region, 'language' => (string) $language]);
                }
                if (!is_array($blocks) || !array_is_list($blocks)) {
                    throw new ExtensionException('packs.error.entry', ['key' => $region, 'field' => $language]);
                }
                $state->checkRefs($blocks, $region);
                $regions[$region][$language] = $blocks;
            }
        }

        return $regions;
    }

    /**
     * @return array{front_page: string, per_page: int}
     *
     * @throws ExtensionException
     */
    private function reading(mixed $value, PackState $state): array
    {
        $value = $this->map($value, 'reading');
        $this->allowKeys($value, ['front_page', 'per_page'], 'reading');
        $front = '';
        if (array_key_exists('front_page', $value)) {
            $front = $state->requireRef($value['front_page'], 'reading', PackState::CONTENT);
        }
        $perPage = $value['per_page'] ?? 10;
        if (!is_int($perPage) || $perPage < 1 || $perPage > 100) {
            throw new ExtensionException('packs.error.field', ['field' => 'reading.per_page']);
        }

        return ['front_page' => $front, 'per_page' => $perPage];
    }

    /**
     * @throws ExtensionException
     */
    /**
     * The plugin an entry needs ("plugin"), or null.
     *
     * @param array<mixed> $entry
     *
     * @throws ExtensionException
     */
    private function plugin(array $entry): ?string
    {
        $plugin = $entry['plugin'] ?? null;
        if ($plugin !== null && (!is_string($plugin) || preg_match('/^[a-z][a-z0-9-]{1,63}$/D', $plugin) !== 1)) {
            throw new ExtensionException('packs.error.entry', ['key' => is_string($entry['key'] ?? null) ? $entry['key'] : '', 'field' => 'plugin']);
        }

        return $plugin;
    }

    private function defineKey(mixed $key, string $kind, PackState $state, ?string $plugin = null): string
    {
        if (!is_string($key) || preg_match(self::KEY, $key) !== 1 || strlen($key) > 96 || $state->kind($key) !== null) {
            throw new ExtensionException('packs.error.key', ['key' => is_string($key) ? $key : '']);
        }
        $state->define($key, $kind, $plugin);

        return $key;
    }

    /**
     * @param array<mixed> $values
     * @param list<string> $allowed
     *
     * @throws ExtensionException
     */
    private function allowKeys(array $values, array $allowed, string $where): void
    {
        foreach (array_keys($values) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw new ExtensionException('packs.error.unknown_key', ['key' => $where . '.' . $key]);
            }
        }
    }
}
