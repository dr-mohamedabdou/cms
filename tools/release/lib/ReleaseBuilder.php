<?php

declare(strict_types=1);

namespace Cms\Tools\Release;

use Cms\Extension\Package\PackageArchive;
use Cms\Foundation\Version;
use Cms\Update\UpdateManifest;

/**
 * Builds a release from a git checkout (ADR-031, docs/RELEASING.md):
 *
 * - cms-X.zip: the install package (code, vendor/, public/, empty storage
 *   folders), ready to upload to shared hosting;
 * - cms-update-X.zip: a signed core update package in the format
 *   Cms\Update\PackageVerifier checks;
 * - SHA256SUMS and its detached signature SHA256SUMS.sig.
 *
 * Only files tracked by git are taken, so local configuration, storage and
 * caches never reach a package. Development tooling only.
 */
final class ReleaseBuilder
{
    /** Top-level entries of the install package (tracked files below them). */
    public const array INCLUDE = [
        '.htaccess', 'bin/', 'bootstrap/', 'config/', 'database/', 'extensions/', 'public/', 'resources/', 'src/', 'storage/',
        'composer.json', 'composer.lock', 'README.md', 'CHANGELOG.md', 'docs/INSTALLATION.md', 'docs/ADMIN_GUIDE.md',
    ];

    /** Path segments the update archive reader accepts (Cms\Extension\Package\PackageArchive). */
    private const string SEGMENTS = '#^[A-Za-z0-9_][A-Za-z0-9_.\-]{0,127}(/[A-Za-z0-9_][A-Za-z0-9_.\-]{0,127})*$#D';

    /** The marker docs/SECURITY.md keeps until the owner sets the address. */
    public const string DISCLOSURE_PLACEHOLDER = 'DISCLOSURE-ADDRESS-PENDING';

    public const string VERSION = '/^[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}(-[0-9A-Za-z.]{1,24})?$/D';

    /** @var \Closure(string): void */
    private \Closure $installVendor;

    /**
     * @param \Closure(string): void $installVendor fills {staging}/vendor with production dependencies
     * @param \Closure(string): void $log
     */
    public function __construct(\Closure $installVendor, private \Closure $log)
    {
        $this->installVendor = $installVendor;
    }

    /**
     * The usual vendor step: `composer install --no-dev` in the staging copy.
     *
     * @return \Closure(string): void
     */
    public static function composer(string $composer = 'composer'): \Closure
    {
        return static function (string $staging) use ($composer): void {
            $command = escapeshellarg($composer) . ' install --no-dev --classmap-authoritative --no-interaction --no-progress --prefer-dist --no-scripts --working-dir=' . escapeshellarg($staging);
            passthru($command, $status);
            if ($status !== 0) {
                throw new \RuntimeException('composer install failed (' . $status . ').');
            }
        };
    }

    /**
     * What stops a final (non-prerelease) version from being published
     * (ADR-045): the vulnerability disclosure address must replace the
     * placeholder in docs/SECURITY.md, and the shipped
     * resources/security/release-keys.json must trust the key that signs the
     * build, or sites could not verify its updates.
     *
     * @return list<string>
     */
    public static function publicationProblems(string $source, KeyFile $key): array
    {
        $problems = [];
        $security = @file_get_contents($source . '/docs/SECURITY.md');
        if (!is_string($security) || str_contains($security, self::DISCLOSURE_PLACEHOLDER)) {
            $problems[] = 'docs/SECURITY.md §14 still has no vulnerability disclosure address (' . self::DISCLOSURE_PLACEHOLDER . ').';
        }
        $keys = json_decode((string) @file_get_contents($source . '/resources/security/release-keys.json'), true);
        $shipped = is_array($keys) && is_array($keys['keys'] ?? null) ? $keys['keys'] : [];
        if (($shipped[$key->keyId] ?? null) !== base64_encode($key->publicKey)) {
            $problems[] = sprintf('resources/security/release-keys.json does not trust the signing key "%s" with its public key.', $key->keyId);
        }

        return $problems;
    }

    /**
     * @return array{install: string, update: string, sums: string, signature: string}
     */
    public function build(string $source, string $version, string $from, KeyFile $key, string $output, bool $allowDirty = false, bool $testBuild = false): array
    {
        foreach (['version' => $version, 'from' => $from] as $name => $value) {
            if (preg_match(self::VERSION, $value) !== 1) {
                throw new \InvalidArgumentException(sprintf('--%s must be a version such as 1.0.0 or 1.0.0-rc.1.', $name));
            }
        }
        if (version_compare($from, $version, '>=')) {
            throw new \InvalidArgumentException('--from must be older than --version.');
        }
        if (!$testBuild && !str_contains($version, '-')) {
            $problems = self::publicationProblems($source, $key);
            if ($problems !== []) {
                throw new \RuntimeException("A final version cannot be built yet:\n- " . implode("\n- ", $problems) . "\n(Use --test-build only for throwaway builds that are never published.)");
            }
        }
        if (!$allowDirty && $this->git($source, ['status', '--porcelain', '--untracked-files=no']) !== '') {
            throw new \RuntimeException('The checkout has uncommitted changes (use --allow-dirty only for tests).');
        }
        if (!is_dir($output) && !mkdir($output, 0o755, true) && !is_dir($output)) {
            throw new \RuntimeException('Cannot create ' . $output . '.');
        }

        $staging = sys_get_temp_dir() . '/cms-release-' . bin2hex(random_bytes(6));
        try {
            ($this->log)('Copying tracked files');
            $emptyDirectories = $this->stage($source, $staging);
            $this->stampVersion($staging, $version);
            ($this->log)('Installing production dependencies');
            ($this->installVendor)($staging);
            if (!is_file($staging . '/vendor/autoload.php')) {
                throw new \RuntimeException('The vendor step left no vendor/autoload.php.');
            }
            // Like every other private folder (SECURITY.md §2); updates keep it in place.
            file_put_contents($staging . '/vendor/.htaccess', (string) file_get_contents($staging . '/src/.htaccess'));
            $files = $this->files($staging);

            $install = $output . '/cms-' . $version . '.zip';
            ($this->log)('Writing ' . basename($install));
            $this->installPackage($install, 'cms-' . $version, $staging, $files, $emptyDirectories);

            $update = $output . '/cms-update-' . $version . '.zip';
            ($this->log)('Writing ' . basename($update));
            $this->updatePackage($update, $version, $from, $staging, $files, $key);
        } finally {
            self::remove($staging);
        }

        $sums = $output . '/SHA256SUMS';
        $lines = '';
        foreach ([$install, $update] as $file) {
            $lines .= hash_file('sha256', $file) . '  ' . basename($file) . "\n";
        }
        file_put_contents($sums, $lines);
        file_put_contents($output . '/SHA256SUMS.sig', $key->sign($lines));

        return ['install' => $install, 'update' => $update, 'sums' => $sums, 'signature' => $output . '/SHA256SUMS.sig'];
    }

    /**
     * Copies the tracked files of the install package into $staging.
     *
     * @return list<string> directories that hold only a .gitkeep
     */
    private function stage(string $source, string $staging): array
    {
        $tracked = array_filter(explode("\0", $this->git($source, ['ls-files', '-z'])), static fn(string $path): bool => $path !== '');
        $empty = [];
        foreach ($tracked as $path) {
            if (!self::included($path)) {
                continue;
            }
            if (basename($path) === '.gitkeep') {
                $empty[] = dirname($path);

                continue;
            }
            $from = $source . '/' . $path;
            if (!is_file($from)) {
                continue; // Deleted in the working tree.
            }
            $to = $staging . '/' . $path;
            if (!is_dir(dirname($to)) && !mkdir(dirname($to), 0o755, true) && !is_dir(dirname($to))) {
                throw new \RuntimeException('Cannot create ' . dirname($to) . '.');
            }
            if (!copy($from, $to)) {
                throw new \RuntimeException('Cannot copy ' . $path . '.');
            }
            chmod($to, is_executable($from) ? 0o755 : 0o644);
        }
        sort($empty);

        return $empty;
    }

    private static function included(string $path): bool
    {
        foreach (self::INCLUDE as $entry) {
            if ($path === $entry || (str_ends_with($entry, '/') && str_starts_with($path, $entry))) {
                return true;
            }
        }

        return false;
    }

    private function stampVersion(string $staging, string $version): void
    {
        $file = $staging . '/src/Foundation/Version.php';
        $count = 0;
        $code = preg_replace("/public const string CORE = '[^']*';/", "public const string CORE = '" . $version . "';", (string) file_get_contents($file), -1, $count);
        if (!is_string($code) || $count !== 1) {
            throw new \RuntimeException('Cannot stamp the version into src/Foundation/Version.php.');
        }
        file_put_contents($file, $code);
    }

    /**
     * Every file in the staging copy, as relative paths, sorted.
     *
     * @return list<string>
     */
    private function files(string $staging): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($staging, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                continue;
            }
            $path = substr($file->getPathname(), strlen($staging) + 1);
            if (str_contains('/' . $path, '/.git/')) {
                continue;
            }
            $files[] = $path;
        }
        sort($files);

        return $files;
    }

    /**
     * @param list<string> $files
     * @param list<string> $emptyDirectories
     */
    private function installPackage(string $zip, string $root, string $staging, array $files, array $emptyDirectories): void
    {
        $archive = self::open($zip);
        foreach ($emptyDirectories as $directory) {
            $archive->addEmptyDir($root . '/' . $directory);
        }
        foreach ($files as $path) {
            $archive->addFile($staging . '/' . $path, $root . '/' . $path);
            $archive->setExternalAttributesName($root . '/' . $path, \ZipArchive::OPSYS_UNIX, ((is_executable($staging . '/' . $path) ? 0o755 : 0o644) | 0o100000) << 16);
        }
        if (!$archive->close()) {
            throw new \RuntimeException('Cannot write ' . $zip . '.');
        }
    }

    /**
     * @param list<string> $files
     */
    private function updatePackage(string $zip, string $version, string $from, string $staging, array $files, KeyFile $key): void
    {
        $hashes = [];
        $directories = [];
        foreach ($files as $path) {
            $directory = UpdateManifest::directoryOf($path, UpdateManifest::DIRECTORIES);
            if ($directory === null || preg_match('#(^|/)\.#', $path) === 1) {
                continue; // Outside the replaced folders, or a dotfile (packages carry none; folders keep their .htaccess).
            }
            if (preg_match(self::SEGMENTS, $path) !== 1 || substr_count($path, '/') > 21 || strlen('cms-update-' . $version . '/files/' . $path) > PackageArchive::MAX_PATH) {
                throw new \RuntimeException('The updater could not unpack ' . $path . '.');
            }
            $hashes[$path] = hash_file('sha256', $staging . '/' . $path);
            $directories[$directory] = true;
        }
        $manifest = json_encode([
            'format' => UpdateManifest::FORMAT,
            'component' => 'core',
            'version' => $version,
            'requires' => ['php' => Version::MIN_PHP, 'from' => $from],
            'directories' => array_values(array_filter(UpdateManifest::DIRECTORIES, static fn(string $d): bool => isset($directories[$d]))),
            'files' => $hashes,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

        $root = 'cms-update-' . $version;
        $archive = self::open($zip);
        $archive->addFromString($root . '/manifest.json', $manifest);
        $archive->addFromString($root . '/manifest.sig', $key->sign($manifest));
        foreach (array_keys($hashes) as $path) {
            $archive->addFile($staging . '/' . $path, $root . '/files/' . $path);
        }
        if (!$archive->close()) {
            throw new \RuntimeException('Cannot write ' . $zip . '.');
        }
    }

    private static function open(string $zip): \ZipArchive
    {
        $archive = new \ZipArchive();
        if ($archive->open($zip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Cannot create ' . $zip . '.');
        }

        return $archive;
    }

    /**
     * @param list<string> $arguments
     */
    private function git(string $source, array $arguments): string
    {
        $command = 'git -C ' . escapeshellarg($source) . ' ' . implode(' ', array_map(escapeshellarg(...), $arguments)) . ' 2>/dev/null';
        $lines = [];
        exec($command, $lines, $status);
        if ($status !== 0) {
            throw new \RuntimeException($source . ' is not a git checkout.');
        }

        return implode("\n", $lines);
    }

    private static function remove(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($path);
    }
}
