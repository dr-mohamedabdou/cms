<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

use Cms\Extension\ExtensionRepository;
use Cms\Extension\Package\PackageChecksum;
use Cms\Extension\Package\TrustedKeys;
use Cms\Foundation\Version;
use Cms\Foundation\VersionConstraint;
use Cms\Theme\ThemeRegistry;

/**
 * Compares the installed plugins and the themes on disk with the
 * registries (ADR-044): which registry lists each one, whether a newer
 * compatible version exists, whether the installed version was withdrawn
 * (with its advisory), and whether it was signed by a revoked key. Reads
 * only: it fetches nothing.
 *
 * @internal
 */
final readonly class ExtensionUpdates
{
    public function __construct(
        private RegistryCatalogue $catalogue,
        private ExtensionRepository $records,
        private ThemeRegistry $themes,
        private TrustedKeys $keys,
    ) {}

    /**
     * @return list<InstalledStatus> plugins, then themes, by slug
     */
    public function all(): array
    {
        $list = [];
        $revoked = $this->keys->revoked();
        foreach ($this->records->all('plugin') as $slug => $record) {
            $list[] = $this->status('plugin', $slug, $record->version, $record->checksum, $record->signatureKeyId === null ? null : ($revoked[$record->signatureKeyId] ?? null));
        }
        foreach ($this->themes->all() as $slug => $theme) {
            $manifest = $theme['manifest'];
            if ($manifest !== null) {
                $list[] = $this->status('theme', $slug, $manifest->version, null, null);
            }
        }

        return $list;
    }

    public function find(string $type, string $slug): ?InstalledStatus
    {
        foreach ($this->all() as $status) {
            if ($status->type === $type && $status->slug === $slug) {
                return $status;
            }
        }

        return null;
    }

    /**
     * Installed extensions that were withdrawn or signed by a revoked key.
     *
     * @return list<InstalledStatus>
     */
    public function notices(): array
    {
        return array_values(array_filter($this->all(), static fn(InstalledStatus $status): bool => $status->needsAttention()));
    }

    /**
     * Installed extensions with a newer version available.
     *
     * @return list<InstalledStatus>
     */
    public function available(): array
    {
        return array_values(array_filter($this->all(), static fn(InstalledStatus $status): bool => $status->update !== null));
    }

    /** Whether this site meets a version's requirements. */
    public static function compatible(RegistryVersion $version): bool
    {
        return VersionConstraint::satisfies($version->requiresCms, Version::CORE)
            && VersionConstraint::satisfies($version->requiresPhp, PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION);
    }

    /** The newest version newer than $installed that is not withdrawn and suits this site. */
    public static function newest(RegistryPackage $package, string $installed): ?RegistryVersion
    {
        foreach ($package->versions as $version) {
            if (version_compare($version->version, $installed, '<=')) {
                break;
            }
            if (!$version->isYanked() && self::compatible($version)) {
                return $version;
            }
        }

        return null;
    }

    private function status(string $type, string $slug, string $version, ?string $checksum, ?string $revokedKey): InstalledStatus
    {
        $found = $this->catalogue->find($type, $slug);
        if ($found === null) {
            return new InstalledStatus($type, $slug, $version, null, null, null, null, false, $revokedKey);
        }
        $package = $found['package'];
        $listed = $package->version($version);
        if ($listed !== null && $checksum === null && $type === 'theme') {
            $checksum = $this->themeChecksum($slug);
        }

        return new InstalledStatus(
            $type,
            $slug,
            $version,
            $found['registry'],
            $package,
            $listed,
            self::newest($package, $version),
            $listed !== null && $checksum !== null && !hash_equals($listed->checksum, $checksum),
            $revokedKey,
        );
    }

    private function themeChecksum(string $slug): ?string
    {
        $theme = $this->themes->find($slug);
        try {
            return $theme === null ? null : PackageChecksum::of($theme->path);
        } catch (\UnexpectedValueException) {
            return null;
        }
    }
}
