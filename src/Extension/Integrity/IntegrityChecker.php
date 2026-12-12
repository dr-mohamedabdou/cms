<?php

declare(strict_types=1);

namespace Cms\Extension\Integrity;

use Cms\Extension\ExtensionRepository;
use Cms\Extension\Package\PackageChecksum;
use Cms\Foundation\Paths;
use Cms\Foundation\Version;

/**
 * Compares the installed code with what was recorded (ADR-029):
 *  - each installed extension with the package checksum recorded at install or upgrade;
 *  - the core with resources/integrity/core.json, written for release builds
 *    by `bin/cms integrity:generate` (development checkouts have none).
 *
 * @internal
 */
final readonly class IntegrityChecker
{
    /** Core directories and files covered by the release manifest, relative to the code root. */
    public const array CORE_PATHS = ['bin', 'config/defaults', 'database', 'resources/lang', 'resources/security', 'resources/views', 'src', 'public/index.php', 'composer.json', 'composer.lock'];

    public function __construct(private Paths $paths, private ExtensionRepository $records) {}

    public function manifestPath(): string
    {
        return $this->paths->resources('integrity/core.json');
    }

    /**
     * @return array{manifest: bool, version: ?string, modified: list<string>, missing: list<string>, added: list<string>}
     */
    public function checkCore(): array
    {
        $file = $this->manifestPath();
        $result = ['manifest' => false, 'version' => null, 'modified' => [], 'missing' => [], 'added' => []];
        if (!is_file($file)) {
            return $result;
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data) || !is_array($data['files'] ?? null)) {
            return ['manifest' => true, 'version' => null, 'modified' => ['resources/integrity/core.json'], 'missing' => [], 'added' => []];
        }
        $result['manifest'] = true;
        $result['version'] = is_string($data['version'] ?? null) ? $data['version'] : null;
        $expected = [];
        foreach ($data['files'] as $path => $hash) {
            if (is_string($hash)) {
                $expected[(string) $path] = $hash;
            }
        }
        $actual = $this->coreFiles();
        foreach ($expected as $path => $hash) {
            if (!isset($actual[$path])) {
                $result['missing'][] = $path;
            } elseif (!hash_equals($hash, $actual[$path])) {
                $result['modified'][] = $path;
            }
        }
        $result['added'] = array_values(array_diff(array_keys($actual), array_keys($expected)));

        return $result;
    }

    /**
     * @return list<array{type: string, slug: string, version: string, status: string}> status: ok, modified, missing or unrecorded
     */
    public function checkExtensions(): array
    {
        $results = [];
        foreach (['plugin' => 'plugins', 'theme' => 'themes'] as $type => $directory) {
            foreach ($this->records->all($type) as $slug => $record) {
                $path = $this->paths->extensions($directory . '/' . $slug);
                if ($record->checksum === null) {
                    $status = 'unrecorded';
                } elseif (!is_dir($path)) {
                    $status = 'missing';
                } else {
                    try {
                        $status = hash_equals($record->checksum, PackageChecksum::of($path)) ? 'ok' : 'modified';
                    } catch (\UnexpectedValueException) {
                        $status = 'modified';
                    }
                }
                $results[] = ['type' => $type, 'slug' => (string) $slug, 'version' => $record->version, 'status' => $status];
            }
        }

        return $results;
    }

    /**
     * Writes resources/integrity/core.json for the current code.
     *
     * @return int the number of files recorded
     */
    public function generate(): int
    {
        $files = $this->coreFiles();
        $directory = dirname($this->manifestPath());
        if (!is_dir($directory) && !mkdir($directory, 0o755, true) && !is_dir($directory)) {
            throw new \RuntimeException('The integrity directory could not be created.');
        }
        $json = json_encode(['version' => Version::CORE, 'algorithm' => 'sha256', 'files' => $files], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($this->manifestPath(), $json . "\n", LOCK_EX) === false) {
            throw new \RuntimeException('The integrity manifest could not be written.');
        }

        return count($files);
    }

    /**
     * @return array<string, string> relative path => SHA-256
     */
    private function coreFiles(): array
    {
        $root = rtrim($this->paths->code(), '/');
        $files = [];
        foreach (self::CORE_PATHS as $path) {
            $full = $root . '/' . $path;
            if (is_file($full)) {
                $files[$path] = (string) hash_file('sha256', $full);
                continue;
            }
            if (!is_dir($full)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($full, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile() && !$file->isLink()) {
                    $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                    $files[$relative] = (string) hash_file('sha256', $file->getPathname());
                }
            }
        }
        ksort($files, SORT_STRING);

        return $files;
    }
}
