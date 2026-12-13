<?php

declare(strict_types=1);

namespace Cms\Tests\Support;

/**
 * Builds signed core update packages for tests (release packaging proper is
 * Phase 12). Development and CI only.
 */
final class UpdatePackageBuilder
{
    public const string KEY_ID = 'test-release';

    /**
     * @return array{secret: string, public: string} the secret key raw, the public key base64
     */
    public static function keyPair(): array
    {
        $pair = sodium_crypto_sign_keypair();

        return ['secret' => sodium_crypto_sign_secretkey($pair), 'public' => base64_encode(sodium_crypto_sign_publickey($pair))];
    }

    /**
     * Every file under $root/$directory, as package paths => contents.
     *
     * @return array<string, string>
     */
    public static function tree(string $root, string $directory): array
    {
        $files = [];
        $base = rtrim($root, '/') . '/' . $directory;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && !str_starts_with($file->getFilename(), '.')) {
                $files[$directory . '/' . substr($file->getPathname(), strlen($base) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    /**
     * @param list<string> $directories
     * @param array<string, string> $files package path => contents
     * @param array<string, mixed> $manifestChanges merged into the manifest before signing
     * @param (callable(string): string)|null $afterSigning changes manifest.json after it was signed
     * @param array<string, string> $extra files added to the archive without being listed (path below the root => contents)
     */
    public static function build(
        string $zip,
        string $version,
        string $from,
        array $directories,
        array $files,
        string $secretKey,
        string $keyId = self::KEY_ID,
        array $manifestChanges = [],
        ?callable $afterSigning = null,
        array $extra = [],
        bool $signed = true,
    ): string {
        $hashes = [];
        foreach ($files as $path => $contents) {
            $hashes[$path] = hash('sha256', $contents);
        }
        $manifest = array_replace([
            'format' => 1,
            'component' => 'core',
            'version' => $version,
            'requires' => ['php' => '8.3.0', 'from' => $from],
            'directories' => $directories,
            'files' => $hashes,
        ], $manifestChanges);
        if ($secretKey === '') {
            throw new \InvalidArgumentException('A secret key is needed.');
        }
        $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $signature = json_encode(['key_id' => $keyId, 'algorithm' => 'ed25519', 'signature' => base64_encode(sodium_crypto_sign_detached($json, $secretKey))], JSON_THROW_ON_ERROR);
        if ($afterSigning !== null) {
            $json = $afterSigning($json);
        }
        $root = 'cms-update-' . $version;
        $archive = new \ZipArchive();
        if ($archive->open($zip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Cannot create ' . $zip);
        }
        $archive->addFromString($root . '/manifest.json', $json);
        if ($signed) {
            $archive->addFromString($root . '/manifest.sig', $signature);
        }
        foreach ($files as $path => $contents) {
            $archive->addFromString($root . '/files/' . $path, $contents);
        }
        foreach ($extra as $path => $contents) {
            $archive->addFromString($root . '/' . $path, $contents);
        }
        $archive->close();

        return $zip;
    }
}
