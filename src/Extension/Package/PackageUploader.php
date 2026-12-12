<?php

declare(strict_types=1);

namespace Cms\Extension\Package;

use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Extension\ExtensionException;
use Cms\Extension\ExtensionPermissions;
use Cms\Extension\ExtensionRepository;
use Cms\Extension\Plugin\ManifestValidator as PluginManifestValidator;
use Cms\Extension\Plugin\PluginDiscovery;
use Cms\Foundation\Paths;
use Cms\Theme\ManifestValidator as ThemeManifestValidator;
use Cms\Theme\ThemeRegistry;

/**
 * Places an uploaded plugin or theme zip on the server (ADR-029):
 *
 *  1. the install policy must allow uploads (`signed_only` or `any`);
 *  2. the archive is extracted with {@see PackageArchive} into a private
 *     temporary directory under storage/;
 *  3. its single top-level folder must be a valid plugin or theme whose slug
 *     is the folder name (a theme may contain no PHP or server files);
 *  4. the signature is checked: an invalid one always refuses the package,
 *     and `signed_only` needs one from a trusted key;
 *  5. the package is copied into extensions/{plugins|themes}/{slug}, which
 *     must not exist yet: an upload never replaces anything.
 *
 * A plugin is only placed on the server: it is installed and activated with
 * the usual lifecycle, which checks it again. A theme is listed on the
 * Appearance screen.
 *
 * @internal
 */
final readonly class PackageUploader
{
    public const string PLUGIN = 'plugin';
    public const string THEME = 'theme';

    public function __construct(
        private InstallPolicy $policy,
        private SignatureVerifier $signatures,
        private ExtensionRepository $records,
        private PluginDiscovery $plugins,
        private ThemeRegistry $themes,
        private Paths $paths,
        private AuthorizerInterface $authorizer,
        private AuditLoggerInterface $audit,
    ) {}

    /**
     * @param string $archive the uploaded file; it is deleted afterwards
     *
     * @throws ExtensionException
     */
    public function upload(string $archive, string $type): UploadedPackage
    {
        try {
            $this->authorizer->authorize(ExtensionPermissions::MANAGE);
            if (!$this->policy->allowsUpload()) {
                throw new ExtensionException('extensions.error.upload_disabled');
            }
            if (!in_array($type, [self::PLUGIN, self::THEME], true)) {
                throw new ExtensionException('extensions.error.upload_type');
            }

            $work = $this->paths->storage('tmp/package-' . bin2hex(random_bytes(16)));
            if (!mkdir($work, 0o700, true)) {
                throw new ExtensionException('extensions.error.archive_write');
            }
            try {
                $root = PackageArchive::extract($archive, $work);

                return $this->place($root, $type);
            } finally {
                PackageArchive::remove($work);
            }
        } finally {
            @unlink($archive);
        }
    }

    /**
     * @throws ExtensionException
     */
    private function place(string $root, string $type): UploadedPackage
    {
        $slug = basename($root);
        [$version, $errors] = $type === self::PLUGIN ? self::plugin($root) : self::theme($root);
        if ($errors !== []) {
            throw new ExtensionException($errors[0][0], $errors[0][1] + ['plugin' => $slug, 'theme' => $slug]);
        }

        try {
            $checksum = PackageChecksum::of($root);
        } catch (\UnexpectedValueException $e) {
            throw new ExtensionException('extensions.error.archive_link', ['path' => $slug], $e);
        }
        $signature = $this->signatures->verify($root, $type, $slug, $version, $checksum);
        if ($signature->isInvalid()) {
            throw new ExtensionException('extensions.error.signature_invalid', ['plugin' => $slug, 'reason' => (string) $signature->reason]);
        }
        if (!$this->policy->acceptsUpload($signature)) {
            throw new ExtensionException('extensions.error.upload_unsigned', ['slug' => $slug]);
        }

        $directory = $this->paths->extensions($type . 's');
        $target = $directory . '/' . $slug;
        if (file_exists($target) || is_link($target) || ($type === self::PLUGIN && $this->records->find(self::PLUGIN, $slug) !== null)) {
            throw new ExtensionException('extensions.error.upload_exists', ['slug' => $slug]);
        }
        if (!is_dir($directory) && !mkdir($directory, 0o755, true) && !is_dir($directory)) {
            throw new ExtensionException('extensions.error.archive_write');
        }
        // mkdir is the claim: if another request created the folder first, this one stops here.
        if (!@mkdir($target, 0o755)) {
            throw new ExtensionException('extensions.error.upload_exists', ['slug' => $slug]);
        }
        try {
            self::copy($root, $target);
            if (!hash_equals($checksum, PackageChecksum::of($target))) {
                throw new ExtensionException('extensions.error.archive_write');
            }
        } catch (\Throwable $e) {
            PackageArchive::remove($target);

            throw $e instanceof ExtensionException ? $e : new ExtensionException('extensions.error.archive_write', [], $e);
        }

        $type === self::PLUGIN ? $this->plugins->forget() : $this->themes->forget();
        $this->audit->record('extension.' . $type . '.uploaded', 'extension', $type . ':' . $slug, [
            'version' => $version,
            'checksum' => $checksum,
            'signature' => $signature->status,
            'signer' => $signature->keyId,
            'policy' => $this->policy->mode(),
        ]);

        return new UploadedPackage($type, $slug, $version, $signature->status);
    }

    /**
     * @return array{0: string, 1: list<array{0: string, 1: array<string, string>}>}
     */
    private static function plugin(string $root): array
    {
        $result = PluginManifestValidator::load($root);

        return [$result['manifest'] === null ? '' : $result['manifest']->version, $result['errors']];
    }

    /**
     * @return array{0: string, 1: list<array{0: string, 1: array<string, string>}>}
     */
    private static function theme(string $root): array
    {
        $result = ThemeManifestValidator::load($root);

        return [$result['manifest'] === null ? '' : $result['manifest']->version, $result['errors']];
    }

    private static function copy(string $source, string $target): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->isLink()) {
                throw new \RuntimeException('Unexpected entry in an extracted package.');
            }
            $destination = $target . substr($file->getPathname(), strlen($source));
            if ($file->isDir()) {
                if (!is_dir($destination) && !mkdir($destination, 0o755)) {
                    throw new \RuntimeException('Could not create ' . $destination);
                }
            } elseif (!copy($file->getPathname(), $destination)) {
                throw new \RuntimeException('Could not copy ' . $destination);
            }
        }
    }
}
