<?php

declare(strict_types=1);

namespace Cms\Update;

/**
 * manifest.json of a core update package (ADR-030):
 * {"format": 1, "component": "core", "version": "1.2.0",
 *  "requires": {"php": "8.3.0", "from": "1.0.0"},
 *  "directories": ["src", "vendor", …],
 *  "files": {"src/Foundation/Version.php": "<sha256>", …}}
 *
 * @internal
 */
final readonly class UpdateManifest
{
    public const int FORMAT = 1;

    /** Directories an update may replace, relative to the code root (public/assets/core: the public path). */
    public const array DIRECTORIES = ['bin', 'bootstrap', 'config/defaults', 'database', 'public/assets/core', 'resources', 'src', 'vendor'];

    private const string VERSION = '/^[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}(-[0-9A-Za-z.]{1,24})?$/D';
    private const string HASH = '/^[0-9a-f]{64}$/D';

    /**
     * @param list<string> $directories
     * @param array<string, string> $files path => sha256
     */
    public function __construct(
        public string $version,
        public string $from,
        public string $php,
        public array $directories,
        public array $files,
    ) {}

    /**
     * @throws UpdateException
     */
    public static function parse(string $json): self
    {
        $data = json_decode($json, true);
        if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT || ($data['component'] ?? null) !== 'core') {
            throw new UpdateException('updates.error.manifest', 'The package manifest is not a core update manifest.');
        }
        $version = $data['version'] ?? null;
        $requires = is_array($data['requires'] ?? null) ? $data['requires'] : [];
        $from = $requires['from'] ?? null;
        $php = $requires['php'] ?? '8.3.0';
        if (!is_string($version) || preg_match(self::VERSION, $version) !== 1 || !is_string($from) || preg_match(self::VERSION, $from) !== 1 || !is_string($php) || preg_match('/^[0-9]{1,2}\.[0-9]{1,2}(\.[0-9]{1,3})?$/D', $php) !== 1) {
            throw new UpdateException('updates.error.manifest', 'The package manifest has an invalid version or requirement.');
        }
        $directories = [];
        foreach (is_array($data['directories'] ?? null) ? $data['directories'] : [] as $directory) {
            if (!is_string($directory) || !in_array($directory, self::DIRECTORIES, true) || in_array($directory, $directories, true)) {
                throw new UpdateException('updates.error.directory', 'The package replaces a directory that updates may not replace.', ['directory' => is_string($directory) ? mb_substr($directory, 0, 60) : '?']);
            }
            $directories[] = $directory;
        }
        if ($directories === []) {
            throw new UpdateException('updates.error.manifest', 'The package replaces nothing.');
        }
        $files = [];
        foreach (is_array($data['files'] ?? null) ? $data['files'] : [] as $path => $hash) {
            $path = (string) $path;
            if (!is_string($hash) || preg_match(self::HASH, $hash) !== 1 || self::directoryOf($path, $directories) === null) {
                throw new UpdateException('updates.error.manifest', 'The package manifest lists an invalid file.', ['path' => mb_substr($path, 0, 120)]);
            }
            $files[$path] = $hash;
        }
        foreach ($directories as $directory) {
            $has = false;
            foreach (array_keys($files) as $path) {
                $has = $has || str_starts_with($path, $directory . '/');
            }
            if (!$has) {
                throw new UpdateException('updates.error.manifest', 'The package manifest replaces a directory without files.', ['directory' => $directory]);
            }
        }

        return new self($version, $from, $php, $directories, $files);
    }

    /**
     * The replaced directory a file belongs to, or null.
     *
     * @param list<string> $directories
     */
    public static function directoryOf(string $path, array $directories): ?string
    {
        if ($path === '' || str_contains($path, '\\') || str_contains($path, "\0")) {
            return null;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }
        foreach ($directories as $directory) {
            if (str_starts_with($path, $directory . '/')) {
                return $directory;
            }
        }

        return null;
    }
}
