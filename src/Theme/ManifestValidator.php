<?php

declare(strict_types=1);

namespace Cms\Theme;

use Cms\Foundation\Version;

/**
 * Reads and checks a theme directory (THEME_DEVELOPMENT.md §3, ADR-027).
 * Every problem is reported, as a translation key with parameters; a theme
 * with any problem cannot be activated.
 *
 * @internal
 */
final class ManifestValidator
{
    public const string SLUG = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D';
    public const string KEY = '/^[a-z][a-z0-9_]{0,63}$/D';
    public const int MAX_MANIFEST_BYTES = 262_144;

    private const array TOP_LEVEL = ['$schema', 'slug', 'name', 'description', 'version', 'requires', 'parent', 'license', 'author', 'supports', 'menu_locations', 'regions', 'templates', 'image_sizes', 'settings', 'assets', 'recommended_plugins'];
    private const string TEMPLATE_KEY = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D';
    private const string ASSET_PATH = '/^assets\/(?:[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*\/)*[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*\.(css|js|mjs)$/D';
    private const string CODE_FILE = '/\.(php\d?|phtml|phar|pht|phps|cgi|pl|py|sh|htaccess|htpasswd|user\.ini)$|^\.ht|^\.user\.ini$/Di';
    private const array SUPPORTS = ['rtl', 'ltr', 'dark_mode', 'block_styles'];
    private const array SETTING_KEYS = ['type', 'default', 'label', 'help', 'options', 'accept', 'max_length'];

    private function __construct() {}

    /**
     * @return array{manifest: ?ThemeManifest, errors: list<array{0: string, 1: array<string, string>}>}
     */
    public static function load(string $directory): array
    {
        $errors = [];
        $dirSlug = basename($directory);
        $file = $directory . '/theme.json';
        if (!is_file($file) || filesize($file) > self::MAX_MANIFEST_BYTES) {
            return ['manifest' => null, 'errors' => [['themes.error.manifest_missing', []]]];
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data) || array_is_list($data)) {
            return ['manifest' => null, 'errors' => [['themes.error.json', []]]];
        }
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::TOP_LEVEL, true)) {
                self::fail($errors, 'themes.error.unknown_key', ['key' => (string) $key]);
            }
        }

        $slug = is_string($data['slug'] ?? null) ? $data['slug'] : '';
        if (preg_match(self::SLUG, $slug) !== 1 || strlen($slug) > 64) {
            self::fail($errors, 'themes.error.slug');
        } elseif ($slug !== $dirSlug) {
            self::fail($errors, 'themes.error.slug_directory', ['slug' => $slug, 'directory' => $dirSlug]);
        }
        $name = self::labels($data['name'] ?? null);
        if ($name === null || $name === []) {
            self::fail($errors, 'themes.error.field', ['field' => 'name']);
        }
        $description = array_key_exists('description', $data) ? self::labels($data['description']) : [];
        if ($description === null) {
            self::fail($errors, 'themes.error.field', ['field' => 'description']);
        }
        $version = is_string($data['version'] ?? null) ? $data['version'] : '';
        if (preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}(?:-[0-9A-Za-z.-]{1,32})?$/D', $version) !== 1) {
            self::fail($errors, 'themes.error.field', ['field' => 'version']);
        }
        $requires = $data['requires'] ?? [];
        $cms = is_array($requires) ? ($requires['cms'] ?? '*') : null;
        if (!is_string($cms) || !self::constraintIsValid($cms)) {
            self::fail($errors, 'themes.error.field', ['field' => 'requires.cms']);
        } elseif (!self::satisfies($cms, Version::CORE)) {
            self::fail($errors, 'themes.error.requires', ['constraint' => $cms, 'version' => Version::CORE]);
        }
        $parent = $data['parent'] ?? null;
        if ($parent !== null && (!is_string($parent) || preg_match(self::SLUG, $parent) !== 1 || $parent === $slug)) {
            self::fail($errors, 'themes.error.field', ['field' => 'parent']);
            $parent = null;
        }
        $license = $data['license'] ?? '';
        $author = $data['author'] ?? '';
        $authorName = is_array($author) ? ($author['name'] ?? '') : $author;
        if (!is_string($license) || !is_string($authorName)) {
            self::fail($errors, 'themes.error.field', ['field' => 'author']);
        }

        $supports = ['rtl' => true, 'ltr' => true, 'dark_mode' => false, 'block_styles' => []];
        $rawSupports = $data['supports'] ?? [];
        if (!is_array($rawSupports) || ($rawSupports !== [] && array_is_list($rawSupports))) {
            self::fail($errors, 'themes.error.field', ['field' => 'supports']);
        } else {
            foreach ($rawSupports as $key => $value) {
                if (!in_array($key, self::SUPPORTS, true)) {
                    self::fail($errors, 'themes.error.unknown_key', ['key' => 'supports.' . $key]);
                } elseif ($key === 'block_styles') {
                    if (!is_array($value) || !array_is_list($value) || array_filter($value, static fn(mixed $s): bool => !is_string($s)) !== []) {
                        self::fail($errors, 'themes.error.field', ['field' => 'supports.block_styles']);
                    } else {
                        /** @var list<string> $value */
                        $supports['block_styles'] = $value;
                    }
                } elseif (!is_bool($value)) {
                    self::fail($errors, 'themes.error.field', ['field' => 'supports.' . $key]);
                } else {
                    $supports[$key] = $value;
                }
            }
        }

        $menuLocations = self::labelMap($data['menu_locations'] ?? [], 'menu_locations', $errors);
        $regions = self::labelMap($data['regions'] ?? [], 'regions', $errors);

        $templates = [];
        $rawTemplates = $data['templates'] ?? [];
        if (!is_array($rawTemplates) || ($rawTemplates !== [] && array_is_list($rawTemplates))) {
            self::fail($errors, 'themes.error.field', ['field' => 'templates']);
        } else {
            foreach ($rawTemplates as $type => $choices) {
                $type = (string) $type;
                if (($type !== '*' && preg_match(self::KEY, $type) !== 1) || !is_array($choices) || ($choices !== [] && array_is_list($choices))) {
                    self::fail($errors, 'themes.error.field', ['field' => 'templates.' . $type]);
                    continue;
                }
                foreach ($choices as $template => $labels) {
                    $template = (string) $template;
                    $labels = self::labels($labels);
                    if (preg_match(self::TEMPLATE_KEY, $template) !== 1 || strlen($template) > 64 || $labels === null) {
                        self::fail($errors, 'themes.error.field', ['field' => 'templates.' . $type . '.' . $template]);
                        continue;
                    }
                    $templates[$type][$template] = $labels;
                }
            }
        }

        $imageSizes = [];
        $rawSizes = $data['image_sizes'] ?? [];
        if (!is_array($rawSizes)) {
            self::fail($errors, 'themes.error.field', ['field' => 'image_sizes']);
        } else {
            foreach ($rawSizes as $size => $spec) {
                $size = (string) $size;
                if (preg_match(self::KEY, $size) !== 1 || !is_array($spec) || count($spec) !== 3
                    || !is_int($spec[0] ?? null) || !is_int($spec[1] ?? null) || $spec[0] < 1 || $spec[1] < 1 || $spec[0] > 4000 || $spec[1] > 4000
                    || !in_array($spec[2] ?? null, ['crop', 'fit'], true)) {
                    self::fail($errors, 'themes.error.field', ['field' => 'image_sizes.' . $size]);
                    continue;
                }
                $imageSizes[$size] = [$spec[0], $spec[1], (string) $spec[2]];
            }
        }

        $settings = [];
        $rawSettings = $data['settings'] ?? [];
        if (!is_array($rawSettings) || ($rawSettings !== [] && array_is_list($rawSettings))) {
            self::fail($errors, 'themes.error.field', ['field' => 'settings']);
        } else {
            foreach ($rawSettings as $key => $spec) {
                $setting = self::setting((string) $key, $spec);
                if ($setting === null) {
                    self::fail($errors, 'themes.error.setting', ['key' => (string) $key]);
                } else {
                    $settings[$setting->key] = $setting;
                }
            }
        }

        $css = [];
        $cssRtl = [];
        $js = [];
        $assets = $data['assets'] ?? [];
        if (!is_array($assets)) {
            self::fail($errors, 'themes.error.field', ['field' => 'assets']);
        } else {
            foreach ($assets as $kind => $list) {
                if (!in_array($kind, ['css', 'css_rtl', 'js'], true) || !is_array($list) || !array_is_list($list)) {
                    self::fail($errors, 'themes.error.field', ['field' => 'assets.' . $kind]);
                    continue;
                }
                foreach ($list as $entry) {
                    $module = true;
                    if ($kind === 'js' && is_array($entry)) {
                        $module = ($entry['type'] ?? 'module') === 'module';
                        $entry = $entry['src'] ?? null;
                    }
                    if (!is_string($entry) || preg_match(self::ASSET_PATH, $entry) !== 1 || !is_file($directory . '/' . $entry)
                        || ($kind === 'js') !== in_array(pathinfo($entry, PATHINFO_EXTENSION), ['js', 'mjs'], true)) {
                        self::fail($errors, 'themes.error.asset', ['path' => is_string($entry) ? $entry : '?']);
                        continue;
                    }
                    match ($kind) {
                        'css' => $css[] = $entry,
                        'css_rtl' => $cssRtl[] = $entry,
                        default => $js[] = ['src' => $entry, 'module' => $module],
                    };
                }
            }
        }

        foreach (self::codeFiles($directory) as $path) {
            self::fail($errors, 'themes.error.code_file', ['path' => $path]);
        }
        if (!is_dir($directory . '/templates')) {
            self::fail($errors, 'themes.error.templates_missing');
        }

        if ($errors !== [] || $name === null || $description === null) {
            return ['manifest' => null, 'errors' => $errors];
        }

        return ['manifest' => new ThemeManifest(
            $slug,
            $directory,
            $name,
            $description,
            $version,
            $parent,
            $supports,
            $menuLocations,
            $regions,
            $templates,
            $imageSizes,
            $settings,
            $css,
            $cssRtl,
            $js,
            is_string($license) ? $license : '',
            is_string($authorName) ? $authorName : '',
            is_file($directory . '/screenshot.webp'),
        ), 'errors' => []];
    }

    /**
     * @param list<array{0: string, 1: array<string, string>}> $errors
     * @param array<string, string> $parameters
     *
     * @param-out list<array{0: string, 1: array<string, string>}> $errors
     */
    private static function fail(array &$errors, string $key, array $parameters = []): void
    {
        $errors[] = [$key, $parameters];
    }

    public static function constraintIsValid(string $constraint): bool
    {
        return $constraint === '*' || preg_match('/^(\^|~|>=)?\d+(\.\d+){0,2}$/D', $constraint) === 1;
    }

    /**
     * Whether a version meets a constraint: "*", ">=1.2", "^1.2" (same major,
     * or same minor below 1.0) or "~1.2" (same minor). Pre-release labels are
     * ignored.
     */
    public static function satisfies(string $constraint, string $version): bool
    {
        if ($constraint === '*') {
            return true;
        }
        preg_match('/^(\^|~|>=)?(.*)$/D', $constraint, $m);
        $operator = $m[1] ?? '';
        $want = array_map(intval(...), array_pad(explode('.', $m[2] ?? '0'), 3, '0'));
        $have = array_map(intval(...), array_pad(explode('.', explode('-', $version)[0]), 3, '0'));
        if (version_compare(implode('.', $have), implode('.', $want), '<')) {
            return false;
        }

        return match ($operator) {
            '>=' => true,
            '~' => $have[0] === $want[0] && $have[1] === $want[1],
            '^' => $have[0] === $want[0] && ($want[0] > 0 || $have[1] === $want[1]),
            default => $have === $want,
        };
    }

    /**
     * @return array<string, string>|null
     */
    private static function labels(mixed $value): ?array
    {
        if (is_string($value) && $value !== '' && mb_strlen($value) <= 191) {
            return ['en' => $value];
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return null;
        }
        $labels = [];
        foreach ($value as $language => $text) {
            if (preg_match('/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})?$/D', (string) $language) !== 1 || !is_string($text) || $text === '' || mb_strlen($text) > 191) {
                return null;
            }
            $labels[(string) $language] = $text;
        }

        return $labels;
    }

    /**
     * @param list<array{0: string, 1: array<string, string>}> $errors
     *
     * @param-out list<array{0: string, 1: array<string, string>}> $errors
     *
     * @return array<string, array<string, string>>
     */
    private static function labelMap(mixed $value, string $field, array &$errors): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            self::fail($errors, 'themes.error.field', ['field' => $field]);

            return [];
        }
        $map = [];
        foreach ($value as $key => $labels) {
            $labels = self::labels($labels);
            if (preg_match(self::KEY, (string) $key) !== 1 || $labels === null) {
                self::fail($errors, 'themes.error.field', ['field' => $field . '.' . $key]);
                continue;
            }
            $map[(string) $key] = $labels;
        }

        return $map;
    }

    private static function setting(string $key, mixed $spec): ?ThemeSetting
    {
        if (preg_match(self::KEY, $key) !== 1 || !is_array($spec) || array_diff(array_keys($spec), self::SETTING_KEYS) !== []) {
            return null;
        }
        $type = $spec['type'] ?? null;
        if (!is_string($type) || !in_array($type, ThemeSetting::TYPES, true)) {
            return null;
        }
        $label = array_key_exists('label', $spec) ? self::labels($spec['label']) : [];
        $help = array_key_exists('help', $spec) ? self::labels($spec['help']) : [];
        if ($label === null || $help === null) {
            return null;
        }
        $options = [];
        if ($type === 'select') {
            $raw = $spec['options'] ?? null;
            if (!is_array($raw) || $raw === [] || array_is_list($raw)) {
                return null;
            }
            foreach ($raw as $value => $labels) {
                $labels = self::labels($labels);
                if (preg_match(self::TEMPLATE_KEY, (string) $value) !== 1 || $labels === null) {
                    return null;
                }
                $options[(string) $value] = $labels;
            }
        } elseif (array_key_exists('options', $spec)) {
            return null;
        }
        $maxLength = $spec['max_length'] ?? ThemeSetting::TEXT_MAX;
        if (!is_int($maxLength) || $maxLength < 1 || $maxLength > ThemeSetting::TEXT_MAX) {
            return null;
        }
        $default = $spec['default'] ?? match ($type) {
            'boolean' => false,
            'select' => (string) array_key_first($options),
            default => '',
        };
        $valid = match ($type) {
            'boolean' => is_bool($default),
            'color' => is_string($default) && ($default === '' || preg_match(ThemeSettingsService::COLOR, $default) === 1),
            'select' => is_string($default) && array_key_exists($default, $options),
            'media' => $default === '',
            default => is_string($default) && mb_strlen($default) <= $maxLength,
        };
        if (!$valid || (!is_string($default) && !is_bool($default))) {
            return null;
        }

        return new ThemeSetting($key, $type, $default, $label, $help, $options, $maxLength);
    }

    /**
     * Files a theme may not contain: anything executable and server
     * configuration (themes contain no PHP, ADR-010).
     *
     * @return list<string> paths relative to the theme directory
     */
    private static function codeFiles(string $directory): array
    {
        $found = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && ($file->isLink() || preg_match(self::CODE_FILE, $file->getFilename()) === 1)) {
                $found[] = substr($file->getPathname(), strlen($directory) + 1);
            }
        }
        sort($found);

        return $found;
    }
}
