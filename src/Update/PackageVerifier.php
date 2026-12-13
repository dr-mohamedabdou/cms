<?php

declare(strict_types=1);

namespace Cms\Update;

use Cms\Extension\ExtensionException;
use Cms\Extension\Package\ArchiveLimits;
use Cms\Extension\Package\PackageArchive;
use Cms\Foundation\Version;

/**
 * Extracts a core update package and checks it before anything changes:
 * the Ed25519 signature over manifest.json by a trusted, unrevoked release
 * key; the version (newer than this one, and this one at least the package's
 * "from"); the PHP requirement; and every file against its SHA-256, with no
 * file missing or unlisted.
 *
 * @internal
 */
final readonly class PackageVerifier
{
    public const int MAX_ARCHIVE_BYTES = 200 * 1024 * 1024;

    public function __construct(private ReleaseKeys $keys) {}

    /**
     * @param string $work an empty folder to extract into
     *
     * @throws UpdateException
     */
    public function open(string $zip, string $work, string $current = Version::CORE): UpdatePackage
    {
        $checksum = is_file($zip) ? hash_file('sha256', $zip) : false;
        if ($checksum === false) {
            throw new UpdateException('updates.error.not_found', 'The update package cannot be read.');
        }
        try {
            $root = PackageArchive::extract($zip, $work, new ArchiveLimits(self::MAX_ARCHIVE_BYTES, 40_000, 64 * 1024 * 1024, 600 * 1024 * 1024, 24));
        } catch (ExtensionException $e) {
            throw new UpdateException('updates.error.archive', 'The update package is not a valid archive.', ['reason' => $e->key], $e);
        }
        $manifestFile = $root . '/manifest.json';
        $signatureFile = $root . '/manifest.sig';
        if (!is_file($manifestFile) || filesize($manifestFile) > 16 * 1024 * 1024) {
            throw new UpdateException('updates.error.manifest', 'The package has no manifest.');
        }
        $bytes = (string) file_get_contents($manifestFile);
        $keyId = $this->verifySignature($bytes, is_file($signatureFile) && filesize($signatureFile) <= 4096 ? (string) file_get_contents($signatureFile) : null);
        $manifest = UpdateManifest::parse($bytes);

        if (version_compare($manifest->version, $current, '<=')) {
            throw new UpdateException('updates.error.not_newer', 'The package is not newer than the installed version.', ['version' => $manifest->version, 'current' => $current]);
        }
        if (version_compare($current, $manifest->from, '<')) {
            throw new UpdateException('updates.error.too_old', 'The installed version is too old for this package; apply the updates in between first.', ['from' => $manifest->from, 'current' => $current]);
        }
        if (version_compare(PHP_VERSION, $manifest->php, '<')) {
            throw new UpdateException('updates.error.php', 'The package needs a newer PHP.', ['php' => $manifest->php]);
        }
        $this->verifyFiles($root, $manifest);

        return new UpdatePackage($manifest, $keyId, $checksum, $root, basename($zip));
    }

    /**
     * @throws UpdateException
     */
    private function verifySignature(string $manifest, ?string $signature): string
    {
        $data = $signature === null ? null : json_decode($signature, true);
        if (!is_array($data)) {
            throw new UpdateException('updates.error.unsigned', 'The package is not signed.');
        }
        $keyId = $data['key_id'] ?? null;
        $encoded = $data['signature'] ?? null;
        if (!is_string($keyId) || ($data['algorithm'] ?? null) !== 'ed25519' || !is_string($encoded)) {
            throw new UpdateException('updates.error.signature', 'The package signature is malformed.');
        }
        if ($this->keys->isRevoked($keyId)) {
            throw new UpdateException('updates.error.revoked_key', 'The package was signed with a revoked key.', ['key' => mb_substr($keyId, 0, 96)]);
        }
        $key = $this->keys->trusted()[$keyId] ?? null;
        if ($key === null || $key === '') {
            throw new UpdateException('updates.error.untrusted_key', 'The package was signed with a key this site does not trust.', ['key' => mb_substr($keyId, 0, 96)]);
        }
        $raw = base64_decode($encoded, true);
        if (!is_string($raw) || strlen($raw) !== SODIUM_CRYPTO_SIGN_BYTES || !sodium_crypto_sign_verify_detached($raw, $manifest, $key)) {
            throw new UpdateException('updates.error.signature', 'The package signature does not match its manifest.');
        }

        return $keyId;
    }

    /**
     * @throws UpdateException
     */
    private function verifyFiles(string $root, UpdateManifest $manifest): void
    {
        $base = $root . '/files';
        $found = [];
        if (is_dir($base)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile()) {
                    $found[substr($file->getPathname(), strlen($base) + 1)] = $file->getPathname();
                }
            }
        }
        foreach ($manifest->files as $path => $hash) {
            if (!isset($found[$path])) {
                throw new UpdateException('updates.error.file_missing', 'A file listed in the manifest is missing.', ['path' => mb_substr($path, 0, 120)]);
            }
            if (!hash_equals($hash, (string) hash_file('sha256', $found[$path]))) {
                throw new UpdateException('updates.error.file_hash', 'A file does not match the manifest.', ['path' => mb_substr($path, 0, 120)]);
            }
            unset($found[$path]);
        }
        if ($found !== []) {
            throw new UpdateException('updates.error.file_unlisted', 'The package contains a file that is not in the manifest.', ['path' => mb_substr((string) array_key_first($found), 0, 120)]);
        }
        foreach (array_diff(scandir($root) ?: [], ['.', '..', 'manifest.json', 'manifest.sig', 'files']) as $extra) {
            throw new UpdateException('updates.error.file_unlisted', 'The package contains a file that is not in the manifest.', ['path' => mb_substr($extra, 0, 120)]);
        }
    }
}
