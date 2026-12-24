<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

use Cms\Backup\Backup;
use Cms\Backup\BackupService;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Extension\ExtensionException;
use Cms\Extension\ExtensionPermissions;
use Cms\Extension\ExtensionRecord;
use Cms\Extension\ExtensionRepository;
use Cms\Extension\Lifecycle\PluginManager;
use Cms\Extension\Package\InstallPolicy;
use Cms\Extension\Package\PackageArchive;
use Cms\Extension\Package\PackageChecksum;
use Cms\Extension\Package\SignatureVerifier;
use Cms\Extension\Plugin\ManifestValidator as PluginManifestValidator;
use Cms\Extension\Plugin\PluginDiscovery;
use Cms\Foundation\Paths;
use Cms\Theme\ManifestValidator as ThemeManifestValidator;
use Cms\Theme\ThemeRegistry;

/**
 * Installs and updates plugins and themes from a registry (ADR-044).
 *
 * The package is downloaded, or uploaded by an administrator when the
 * server cannot reach the registry, and must match the registry's entry
 * exactly: its size and archive hash, then (after the hardened extraction
 * of uploads) its folder name, type, slug, version, capabilities and file
 * checksum, and a signature by the vendor key the entry names, which the
 * registry vouches for and nobody has revoked. Withdrawn versions,
 * downgrades and versions this site cannot run are refused.
 *
 * An update moves the installed folder aside and the new one into place
 * with one rename each, then runs the plugin's upgrade. If anything fails,
 * the previous folder is put back; migrations that already ran are not
 * undone. A database backup is taken first unless the caller says not to.
 *
 * Needs `extensions.manage` and the `signed_only` or `any` install policy.
 *
 * @internal
 */
final readonly class MarketplaceInstaller
{
    public const string PLUGIN = 'plugin';
    public const string THEME = 'theme';

    public function __construct(
        private RegistryConfig $config,
        private RegistryCatalogue $catalogue,
        private RegistryTransport $transport,
        private InstallPolicy $policy,
        private PluginManager $plugins,
        private ExtensionRepository $records,
        private PluginDiscovery $discovery,
        private ThemeRegistry $themes,
        private BackupService $backups,
        private Paths $paths,
        private AuthorizerInterface $authorizer,
        private AuditLoggerInterface $audit,
    ) {}

    /**
     * Installs a listed plugin (installed, not activated) or theme (placed
     * on the server, not activated).
     *
     * @param ?string $version the newest suitable version when null
     * @param ?string $archive an uploaded package to use instead of downloading it; deleted afterwards
     *
     * @throws ExtensionException
     */
    public function install(string $type, string $slug, ?string $version = null, ?string $archive = null): MarketplaceResult
    {
        try {
            [$registry, $package] = $this->begin($type, $slug);
            if ($this->present($type, $slug)) {
                throw new ExtensionException('marketplace.error.already_present', ['slug' => $slug]);
            }
            $entry = $this->choose($package, $version, null);

            return $this->locked(function () use ($registry, $package, $entry, $archive): MarketplaceResult {
                $work = $this->workDirectory();
                try {
                    $root = $this->fetch($registry, $package, $entry, $archive, $work);
                    $target = $this->paths->extensions($package->type . 's/' . $package->slug);
                    if (file_exists($target) || is_link($target)) {
                        throw new ExtensionException('marketplace.error.already_present', ['slug' => $package->slug]);
                    }
                    $this->ensureDirectory(dirname($target));
                    if (!@rename($root, $target)) {
                        throw new ExtensionException('marketplace.error.place_failed', ['slug' => $package->slug]);
                    }
                    $this->forget();
                    if ($package->type === self::PLUGIN) {
                        try {
                            $this->plugins->install($package->slug);
                        } catch (\Throwable $e) {
                            PackageArchive::remove($target);
                            $this->forget();

                            throw $e;
                        }
                    }
                } finally {
                    PackageArchive::remove($work);
                }
                $this->audit->record('extension.marketplace.installed', 'extension', $package->type . ':' . $package->slug, $this->context($registry, $entry));

                return new MarketplaceResult($package->type, $package->slug, $entry->version, null, $registry);
            });
        } finally {
            if ($archive !== null) {
                @unlink($archive);
            }
        }
    }

    /**
     * Updates an installed plugin or theme to a newer listed version.
     *
     * @param ?string $version the newest suitable version when null
     * @param ?string $archive an uploaded package to use instead of downloading it; deleted afterwards
     * @param bool $backup take a database backup first (plugins)
     *
     * @throws ExtensionException
     */
    public function update(string $type, string $slug, ?string $version = null, ?string $archive = null, bool $backup = true): MarketplaceResult
    {
        try {
            [$registry, $package] = $this->begin($type, $slug);
            $installed = $this->installedVersion($type, $slug) ?? throw new ExtensionException('marketplace.error.not_present', ['slug' => $slug]);
            $entry = $this->choose($package, $version, $installed);

            return $this->locked(function () use ($registry, $package, $entry, $archive, $installed, $backup): MarketplaceResult {
                $work = $this->workDirectory();
                $previous = null;
                $backupId = null;
                $deactivated = false;
                try {
                    $staged = $this->fetch($registry, $package, $entry, $archive, $work);
                    if ($backup && $package->type === self::PLUGIN) {
                        try {
                            $backupId = $this->backups->create(Backup::DATABASE, Backup::PRE_UPDATE, null, false, sprintf('Before updating plugin %s from %s to %s', $package->slug, $installed, $entry->version))->uuid;
                        } catch (\Throwable $e) {
                            throw new ExtensionException('marketplace.error.backup_failed', ['message' => mb_substr($e->getMessage(), 0, 300)], $e);
                        }
                    }
                    $target = $this->paths->extensions($package->type . 's/' . $package->slug);
                    $previous = $this->swap($staged, $target, $package);
                    if ($package->type === self::PLUGIN) {
                        $wasActive = $this->records->find(self::PLUGIN, $package->slug)?->isActive() ?? false;
                        try {
                            $record = $this->plugins->upgrade($package->slug);
                        } catch (\Throwable $e) {
                            $this->restore($previous, $target);
                            $previous = null;

                            throw $e instanceof ExtensionException && $e->key !== 'extensions.error.upgrade_failed'
                                ? $e
                                : new ExtensionException('marketplace.error.update_failed', ['slug' => $package->slug, 'message' => mb_substr($e->getMessage(), 0, 300)], $e);
                        }
                        $deactivated = $wasActive && $record->status === ExtensionRecord::INACTIVE;
                    }
                    $this->keepPrevious($previous, $package);
                    $previous = null;
                } finally {
                    if ($previous !== null) {
                        $this->restore($previous, $this->paths->extensions($package->type . 's/' . $package->slug));
                    }
                    PackageArchive::remove($work);
                }
                $this->audit->record('extension.marketplace.updated', 'extension', $package->type . ':' . $package->slug, $this->context($registry, $entry) + [
                    'from' => $installed,
                    'backup' => $backupId,
                    'deactivated' => $deactivated,
                ]);

                return new MarketplaceResult($package->type, $package->slug, $entry->version, $installed, $registry, $deactivated, $backupId);
            });
        } finally {
            if ($archive !== null) {
                @unlink($archive);
            }
        }
    }

    /**
     * Whether a registry install or update is allowed by the install policy.
     */
    public function allowed(): bool
    {
        return $this->policy->allowsUpload();
    }

    /**
     * @return array{0: string, 1: RegistryPackage}
     *
     * @throws ExtensionException
     */
    private function begin(string $type, string $slug): array
    {
        $this->authorizer->authorize(ExtensionPermissions::MANAGE);
        if (!$this->policy->allowsUpload()) {
            throw new ExtensionException('marketplace.error.policy', ['policy' => $this->policy->mode()]);
        }
        if (!in_array($type, [self::PLUGIN, self::THEME], true) || preg_match(IndexParser::SLUG, $slug) !== 1) {
            throw new ExtensionException('marketplace.error.not_listed', ['slug' => mb_substr($slug, 0, 64)]);
        }
        $found = $this->catalogue->find($type, $slug) ?? throw new ExtensionException('marketplace.error.not_listed', ['slug' => $slug]);

        return [$found['registry'], $found['package']];
    }

    /**
     * @throws ExtensionException
     */
    private function choose(RegistryPackage $package, ?string $version, ?string $installed): RegistryVersion
    {
        if ($version === null) {
            $entry = ExtensionUpdates::newest($package, $installed ?? '0.0.0-0');
            if ($entry === null) {
                throw new ExtensionException($installed === null ? 'marketplace.error.no_version' : 'marketplace.error.up_to_date', ['slug' => $package->slug, 'version' => (string) $installed]);
            }

            return $entry;
        }
        $entry = $package->version($version) ?? throw new ExtensionException('marketplace.error.version_not_listed', ['slug' => $package->slug, 'version' => mb_substr($version, 0, 64)]);
        if ($entry->isYanked()) {
            throw new ExtensionException('marketplace.error.yanked', ['slug' => $package->slug, 'version' => $entry->version, 'reason' => $entry->yank->reason ?? '']);
        }
        if ($installed !== null && version_compare($entry->version, $installed, '<=')) {
            throw new ExtensionException('marketplace.error.not_newer', ['slug' => $package->slug, 'version' => $entry->version, 'installed' => $installed]);
        }
        if (!ExtensionUpdates::compatible($entry)) {
            throw new ExtensionException('marketplace.error.incompatible', ['slug' => $package->slug, 'version' => $entry->version, 'cms' => $entry->requiresCms, 'php' => $entry->requiresPhp]);
        }

        return $entry;
    }

    /**
     * Gets the archive, checks it against the entry and extracts it.
     *
     * @return string the extracted package folder, inside $work
     *
     * @throws ExtensionException
     */
    private function fetch(string $registry, RegistryPackage $package, RegistryVersion $entry, ?string $upload, string $work): string
    {
        $zip = $work . '/package.zip';
        if ($upload !== null) {
            if (!is_file($upload) || !@copy($upload, $zip)) {
                throw new ExtensionException('marketplace.error.download_failed', ['slug' => $package->slug, 'reason' => 'the uploaded file cannot be read']);
            }
        } else {
            $this->download($registry, $entry, $zip, $package->slug);
        }
        clearstatcache(true, $zip);
        if (filesize($zip) !== $entry->size || !hash_equals($entry->archiveSha256, (string) hash_file('sha256', $zip))) {
            throw new ExtensionException('marketplace.error.archive_mismatch', ['slug' => $package->slug, 'version' => $entry->version]);
        }

        $root = PackageArchive::extract($zip, $work . '/extracted');
        if (basename($root) !== $package->slug) {
            throw new ExtensionException('marketplace.error.package_mismatch', ['slug' => $package->slug, 'detail' => 'folder ' . basename($root)]);
        }
        if ($package->type === self::PLUGIN) {
            $result = PluginManifestValidator::load($root);
            $manifest = $result['manifest'];
            $found = $manifest === null ? null : ['slug' => $manifest->slug, 'version' => $manifest->version, 'capabilities' => $manifest->capabilities];
        } else {
            $result = ThemeManifestValidator::load($root);
            $manifest = $result['manifest'];
            $found = $manifest === null ? null : ['slug' => $manifest->slug, 'version' => $manifest->version, 'capabilities' => []];
        }
        if ($found === null) {
            throw new ExtensionException('marketplace.error.package_mismatch', ['slug' => $package->slug, 'detail' => 'invalid manifest']);
        }
        if ($found['slug'] !== $package->slug || $found['version'] !== $entry->version) {
            throw new ExtensionException('marketplace.error.package_mismatch', ['slug' => $package->slug, 'detail' => $found['slug'] . ' ' . $found['version']]);
        }
        $requested = $found['capabilities'];
        $listed = $entry->capabilities;
        sort($requested);
        sort($listed);
        if ($requested !== $listed) {
            throw new ExtensionException('marketplace.error.package_mismatch', ['slug' => $package->slug, 'detail' => 'capabilities ' . implode(', ', $requested)]);
        }
        try {
            $checksum = PackageChecksum::of($root);
        } catch (\UnexpectedValueException $e) {
            throw new ExtensionException('extensions.error.archive_link', ['path' => $package->slug], $e);
        }
        if (!hash_equals($entry->checksum, $checksum)) {
            throw new ExtensionException('marketplace.error.checksum_mismatch', ['slug' => $package->slug, 'version' => $entry->version]);
        }

        $index = $this->catalogue->index($registry);
        $vendor = $index?->vendors[$entry->keyId] ?? null;
        if ($vendor === null || $vendor->revoked || $this->catalogue->revocation($entry->keyId, $vendor->publicKey) !== null) {
            throw new ExtensionException('marketplace.error.vendor_key', ['slug' => $package->slug, 'key' => $entry->keyId]);
        }
        $signature = SignatureVerifier::verifyWith([$entry->keyId => $vendor->publicKey], [], $root, $package->type, $package->slug, $entry->version, $checksum);
        if (!$signature->isVerified() || $signature->keyId !== $entry->keyId) {
            throw new ExtensionException('marketplace.error.signature', ['slug' => $package->slug, 'reason' => (string) ($signature->reason ?? $signature->status)]);
        }
        @unlink($zip);

        return $root;
    }

    /**
     * @throws ExtensionException
     */
    private function download(string $registry, RegistryVersion $entry, string $zip, string $slug): void
    {
        $source = $this->config->source($registry) ?? throw new ExtensionException('marketplace.error.unknown_registry', ['registry' => $registry]);
        $location = $source->resolve($entry->download);
        if (!$source->isRemote()) {
            if (!is_file($location) || is_link($location) || filesize($location) !== $entry->size || !@copy($location, $zip)) {
                throw new ExtensionException('marketplace.error.download_failed', ['slug' => $slug, 'reason' => 'the package file cannot be read']);
            }

            return;
        }
        try {
            $this->transport->download($location, $zip, $entry->size);
        } catch (\RuntimeException $e) {
            throw new ExtensionException('marketplace.error.download_failed', ['slug' => $slug, 'reason' => $e->getMessage()], $e);
        }
    }

    /**
     * Moves the installed folder aside and the staged one into place.
     *
     * @return string where the installed folder now is
     *
     * @throws ExtensionException
     */
    private function swap(string $staged, string $target, RegistryPackage $package): string
    {
        $previous = $this->root() . '/swap-' . bin2hex(random_bytes(8));
        if (!is_dir($target) || is_link($target) || !@rename($target, $previous)) {
            throw new ExtensionException('marketplace.error.place_failed', ['slug' => $package->slug]);
        }
        if (!@rename($staged, $target)) {
            @rename($previous, $target);

            throw new ExtensionException('marketplace.error.place_failed', ['slug' => $package->slug]);
        }
        $this->forget();

        return $previous;
    }

    private function restore(string $previous, string $target): void
    {
        PackageArchive::remove($target);
        @rename($previous, $target);
        $this->forget();
    }

    /** Keeps the replaced folder as previous/{type}-{slug}, replacing an older one. */
    private function keepPrevious(string $previous, RegistryPackage $package): void
    {
        $keep = $this->root() . '/previous/' . $package->type . '-' . $package->slug;
        PackageArchive::remove($keep);
        $this->ensureDirectory(dirname($keep));
        if (!@rename($previous, $keep)) {
            PackageArchive::remove($previous);
        }
    }

    private function installedVersion(string $type, string $slug): ?string
    {
        if ($type === self::PLUGIN) {
            return $this->records->find(self::PLUGIN, $slug)?->version;
        }
        $this->themes->forget();

        return $this->themes->find($slug)?->version;
    }

    private function present(string $type, string $slug): bool
    {
        $target = $this->paths->extensions($type . 's/' . $slug);

        return file_exists($target) || is_link($target) || ($type === self::PLUGIN && $this->records->find(self::PLUGIN, $slug) !== null);
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     *
     * @throws ExtensionException
     */
    private function locked(callable $work): mixed
    {
        $this->ensureDirectory($this->root());
        $lock = @fopen($this->root() . '/lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new ExtensionException('marketplace.error.busy');
        }
        try {
            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Working folders live beside extensions/plugins and extensions/themes, so every move is one rename on one filesystem. */
    private function root(): string
    {
        return $this->paths->extensions('.cms-marketplace');
    }

    private function workDirectory(): string
    {
        $work = $this->root() . '/work-' . bin2hex(random_bytes(12));
        if (!@mkdir($work . '/extracted', 0o700, true)) {
            throw new ExtensionException('extensions.error.archive_write');
        }

        return $work;
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0o755, true) && !is_dir($directory)) {
            throw new ExtensionException('extensions.error.archive_write');
        }
    }

    private function forget(): void
    {
        $this->discovery->forget();
        $this->themes->forget();
    }

    /**
     * @return array<string, mixed>
     */
    private function context(string $registry, RegistryVersion $entry): array
    {
        return [
            'registry' => $registry,
            'version' => $entry->version,
            'key_id' => $entry->keyId,
            'checksum' => $entry->checksum,
            'archive_sha256' => $entry->archiveSha256,
            'review_sha256' => $entry->reviewSha256,
        ];
    }
}
