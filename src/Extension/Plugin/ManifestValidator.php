<?php

declare(strict_types=1);

namespace Cms\Extension\Plugin;

use Cms\Extension\Api\Capability;
use Cms\Foundation\VersionConstraint;

/**
 * Reads and checks a plugin directory. Every problem is reported as a
 * translation key with parameters; a plugin with any problem cannot be
 * installed or activated.
 *
 * @internal
 */
final class ManifestValidator
{
    /** Slugs are 3 to 40 characters, so table names stay within MySQL's 64. */
    public const string SLUG = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D';
    public const int MAX_SLUG = 40;
    public const int MAX_MANIFEST_BYTES = 262_144;
    public const string VERSION = '/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]{1,32})?$/D';

    private const array TOP_LEVEL = ['$schema', 'slug', 'name', 'description', 'version', 'type', 'requires', 'suggests', 'autoload', 'entry', 'permissions', 'provides', 'license', 'author', 'homepage'];
    private const string NAMESPACE = '/^[A-Z][A-Za-z0-9_]*(?:\\\\[A-Z][A-Za-z0-9_]*)*\\\\$/D';
    private const string CLASS_NAME = '/^[A-Z][A-Za-z0-9_]*(?:\\\\[A-Z][A-Za-z0-9_]*)+$/D';
    private const string DIRECTORY = '/^(?:[A-Za-z0-9_-]+\/)*$/D';
    /** Namespaces a plugin may not claim. */
    private const array RESERVED_NAMESPACES = ['Cms\\', 'Psr\\', 'Twig\\', 'Symfony\\', 'DI\\', 'Monolog\\', 'Nyholm\\', 'FastRoute\\', 'BaconQrCode\\', 'PHPUnit\\'];
    /** Slugs that would collide with core paths or settings. */
    public const array RESERVED_SLUGS = ['admin', 'api', 'assets', 'core', 'install', 'login', 'logout', 'account', 'media', 'search', 'sitemaps', 'system', 'theme', 'plugin', 'ext'];

    private function __construct() {}

    /**
     * @return array{manifest: ?PluginManifest, errors: list<array{0: string, 1: array<string, string>}>}
     */
    public static function load(string $directory): array
    {
        $errors = [];
        $file = $directory . '/plugin.json';
        if (!is_file($file) || is_link($file) || filesize($file) > self::MAX_MANIFEST_BYTES) {
            return ['manifest' => null, 'errors' => [['extensions.error.manifest_missing', []]]];
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data) || array_is_list($data)) {
            return ['manifest' => null, 'errors' => [['extensions.error.json', []]]];
        }
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::TOP_LEVEL, true)) {
                self::fail($errors, 'extensions.error.unknown_key', ['key' => (string) $key]);
            }
        }

        $directorySlug = basename($directory);
        $slug = is_string($data['slug'] ?? null) ? $data['slug'] : '';
        if (!self::slugIsValid($slug)) {
            self::fail($errors, 'extensions.error.slug');
        } elseif ($slug !== $directorySlug) {
            self::fail($errors, 'extensions.error.slug_directory', ['slug' => $slug, 'directory' => $directorySlug]);
        }
        $name = self::labels($data['name'] ?? null, 191);
        if ($name === null || $name === []) {
            self::fail($errors, 'extensions.error.field', ['field' => 'name']);
        }
        $description = self::labels($data['description'] ?? [], 500);
        if ($description === null) {
            self::fail($errors, 'extensions.error.field', ['field' => 'description']);
        }
        $version = is_string($data['version'] ?? null) ? $data['version'] : '';
        if (preg_match(self::VERSION, $version) !== 1) {
            self::fail($errors, 'extensions.error.field', ['field' => 'version']);
        }
        $type = $data['type'] ?? 'plugin';
        if (!in_array($type, ['plugin', 'module'], true)) {
            self::fail($errors, 'extensions.error.field', ['field' => 'type']);
            $type = 'plugin';
        }

        $requires = $data['requires'] ?? [];
        $requiresCms = '*';
        $requiresPhp = '*';
        $requiredPlugins = [];
        if (!is_array($requires) || ($requires !== [] && array_is_list($requires))) {
            self::fail($errors, 'extensions.error.field', ['field' => 'requires']);
        } else {
            foreach (array_keys($requires) as $key) {
                if (!in_array($key, ['cms', 'php', 'plugins', 'extensions'], true)) {
                    self::fail($errors, 'extensions.error.unknown_key', ['key' => 'requires.' . $key]);
                }
            }
            $requiresCms = self::constraint($requires['cms'] ?? '*', 'requires.cms', $errors);
            $requiresPhp = self::constraint($requires['php'] ?? '*', 'requires.php', $errors);
            $requiredPlugins = self::pluginConstraints($requires['plugins'] ?? [], 'requires.plugins', $errors);
            $extensions = $requires['extensions'] ?? [];
            if (!is_array($extensions) || !array_is_list($extensions)) {
                self::fail($errors, 'extensions.error.field', ['field' => 'requires.extensions']);
            } else {
                foreach ($extensions as $extension) {
                    if (!is_string($extension) || preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $extension) !== 1) {
                        self::fail($errors, 'extensions.error.field', ['field' => 'requires.extensions']);
                    }
                }
            }
        }
        $suggests = $data['suggests'] ?? [];
        if (!is_array($suggests)) {
            self::fail($errors, 'extensions.error.field', ['field' => 'suggests']);
        } else {
            self::pluginConstraints($suggests['plugins'] ?? [], 'suggests.plugins', $errors);
        }

        $autoload = [];
        $psr4 = is_array($data['autoload'] ?? null) ? ($data['autoload']['psr-4'] ?? null) : null;
        if (!is_array($psr4) || $psr4 === [] || array_is_list($psr4) || count($data['autoload']) !== 1) {
            self::fail($errors, 'extensions.error.field', ['field' => 'autoload']);
        } else {
            foreach ($psr4 as $namespace => $path) {
                $namespace = (string) $namespace;
                if (preg_match(self::NAMESPACE, $namespace) !== 1 || !is_string($path) || preg_match(self::DIRECTORY, $path) !== 1 || str_starts_with($path, '.') || $path === '') {
                    self::fail($errors, 'extensions.error.field', ['field' => 'autoload']);
                    continue;
                }
                foreach (self::RESERVED_NAMESPACES as $reserved) {
                    if (str_starts_with($namespace, $reserved)) {
                        self::fail($errors, 'extensions.error.namespace', ['namespace' => rtrim($namespace, '\\')]);
                        continue 2;
                    }
                }
                $autoload[$namespace] = rtrim($path, '/');
            }
        }

        $entry = is_string($data['entry'] ?? null) ? $data['entry'] : '';
        if (preg_match(self::CLASS_NAME, $entry) !== 1) {
            self::fail($errors, 'extensions.error.field', ['field' => 'entry']);
        } else {
            $covered = false;
            foreach (array_keys($autoload) as $namespace) {
                $covered = $covered || str_starts_with($entry, $namespace);
            }
            if (!$covered) {
                self::fail($errors, 'extensions.error.entry_namespace');
            }
        }

        $capabilities = [];
        $requested = $data['permissions'] ?? [];
        if (!is_array($requested) || !array_is_list($requested)) {
            self::fail($errors, 'extensions.error.field', ['field' => 'permissions']);
        } else {
            foreach ($requested as $capability) {
                if (!is_string($capability)) {
                    self::fail($errors, 'extensions.error.field', ['field' => 'permissions']);
                } elseif (in_array($capability, Capability::NOT_YET_AVAILABLE, true)) {
                    self::fail($errors, 'extensions.error.capability_unavailable', ['capability' => $capability]);
                } elseif (!in_array($capability, Capability::AVAILABLE, true)) {
                    self::fail($errors, 'extensions.error.capability_unknown', ['capability' => $capability]);
                } elseif (!in_array($capability, $capabilities, true)) {
                    $capabilities[] = $capability;
                }
            }
        }
        if (!in_array(Capability::SETTINGS, $capabilities, true)) {
            $capabilities[] = Capability::SETTINGS;
        }
        sort($capabilities);

        $provides = $data['provides'] ?? [];
        if (!is_array($provides) || ($provides !== [] && array_is_list($provides))) {
            self::fail($errors, 'extensions.error.field', ['field' => 'provides']);
        }
        $license = $data['license'] ?? '';
        if (!is_string($license) || mb_strlen($license) > 64) {
            self::fail($errors, 'extensions.error.field', ['field' => 'license']);
            $license = '';
        }
        $author = $data['author'] ?? [];
        $authorName = is_array($author) && is_string($author['name'] ?? null) ? $author['name'] : (is_string($author) ? $author : '');
        if (mb_strlen($authorName) > 191) {
            self::fail($errors, 'extensions.error.field', ['field' => 'author']);
            $authorName = '';
        }
        $homepage = $data['homepage'] ?? null;
        if ($homepage !== null && (!is_string($homepage) || preg_match('#^https://[^\s<>"\']{1,2000}$#D', $homepage) !== 1)) {
            self::fail($errors, 'extensions.error.field', ['field' => 'homepage']);
        }

        if ($errors !== []) {
            return ['manifest' => null, 'errors' => $errors];
        }

        /** @var array<string, mixed> $data */
        return ['manifest' => new PluginManifest(
            slug: $slug,
            path: $directory,
            name: $name ?? [],
            description: $description ?? [],
            version: $version,
            type: (string) $type,
            requiresCms: $requiresCms,
            requiresPhp: $requiresPhp,
            requiredPlugins: $requiredPlugins,
            autoload: $autoload,
            entry: $entry,
            capabilities: $capabilities,
            license: $license,
            author: $authorName,
            raw: $data,
        ), 'errors' => []];
    }

    public static function slugIsValid(string $slug): bool
    {
        return preg_match(self::SLUG, $slug) === 1
            && strlen($slug) >= 3 && strlen($slug) <= self::MAX_SLUG
            && !in_array($slug, self::RESERVED_SLUGS, true);
    }

    /**
     * @param list<array{0: string, 1: array<string, string>}> $errors
     */
    private static function constraint(mixed $value, string $field, array &$errors): string
    {
        if (!is_string($value) || !VersionConstraint::isValid($value)) {
            self::fail($errors, 'extensions.error.field', ['field' => $field]);

            return '*';
        }

        return $value;
    }

    /**
     * @param list<array{0: string, 1: array<string, string>}> $errors
     *
     * @return array<string, string>
     */
    private static function pluginConstraints(mixed $value, string $field, array &$errors): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            self::fail($errors, 'extensions.error.field', ['field' => $field]);

            return [];
        }
        $result = [];
        foreach ($value as $slug => $constraint) {
            if (!self::slugIsValid((string) $slug) || !is_string($constraint) || !VersionConstraint::isValid($constraint)) {
                self::fail($errors, 'extensions.error.field', ['field' => $field]);
                continue;
            }
            $result[(string) $slug] = $constraint;
        }

        return $result;
    }

    /**
     * @return array<string, string>|null
     */
    private static function labels(mixed $value, int $max): ?array
    {
        if (is_string($value) && $value !== '' && mb_strlen($value) <= $max) {
            return ['en' => $value];
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return null;
        }
        $labels = [];
        foreach ($value as $language => $text) {
            if (preg_match('/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})?$/D', (string) $language) !== 1 || !is_string($text) || $text === '' || mb_strlen($text) > $max) {
                return null;
            }
            $labels[(string) $language] = $text;
        }

        return $labels;
    }

    /**
     * @param list<array{0: string, 1: array<string, string>}> $errors
     * @param array<string, string> $parameters
     */
    private static function fail(array &$errors, string $key, array $parameters = []): void
    {
        $errors[] = [$key, $parameters];
    }
}
