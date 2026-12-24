<?php

declare(strict_types=1);

namespace Cms\Tools\Marketplace;

use Cms\Extension\Marketplace\IndexParser;
use Cms\Extension\Marketplace\IndexSignature;
use Cms\Extension\Marketplace\IndexWriter;
use Cms\Extension\Marketplace\RegistryIndex;
use Cms\Extension\Marketplace\RegistryPackage;
use Cms\Extension\Marketplace\RegistryVersion;
use Cms\Extension\Marketplace\VendorKey;
use Cms\Extension\Marketplace\Yank;
use Cms\Extension\Package\PackageArchive;
use Cms\Extension\Package\PackageChecksum;
use Cms\Extension\Package\SignatureVerifier;
use Cms\Extension\Plugin\ManifestValidator as PluginManifestValidator;
use Cms\Theme\ManifestValidator as ThemeManifestValidator;
use Cms\Tools\Release\KeyFile;

/**
 * A registry folder (ADR-044, docs/MARKETPLACE.md §4), kept by the registry
 * operator and served as static files:
 *
 *     draft.json                      what the next build signs
 *     index.json, index.json.sig      the last build, which sites fetch
 *     packages/{type}/{slug}/{slug}-{version}.zip
 *     reviews/{type}-{slug}-{version}.json and .md
 *
 * Only reviewed packages that verify with a vendor key the registry lists
 * are added. Every build raises the serial.
 */
final class RegistryWorkspace
{
    private function __construct(private readonly string $directory) {}

    public static function init(string $directory, string $name, \DateTimeImmutable $now): self
    {
        if (preg_match(IndexParser::NAME, $name) !== 1 || strlen($name) > 64) {
            throw new \InvalidArgumentException('A registry name is lower-case letters, digits and hyphens.');
        }
        if (is_file($directory . '/draft.json')) {
            throw new \RuntimeException('A registry already exists in ' . $directory . '.');
        }
        if (!is_dir($directory) && !mkdir($directory, 0o755, true)) {
            throw new \RuntimeException('Cannot create ' . $directory . '.');
        }
        $workspace = new self(rtrim($directory, '/'));
        $workspace->write(new RegistryIndex($name, 0, $now, [], []));

        return $workspace;
    }

    public static function open(string $directory): self
    {
        if (!is_file($directory . '/draft.json')) {
            throw new \RuntimeException('No registry in ' . $directory . ' (run init first).');
        }

        return new self(rtrim($directory, '/'));
    }

    public function name(): string
    {
        return $this->draft()->registry;
    }

    public function addVendor(string $keyId, string $vendor, string $publicKey): void
    {
        $draft = $this->draft();
        $raw = base64_decode($publicKey, true);
        if (preg_match(IndexParser::KEY_ID, $keyId) !== 1 || !is_string($raw) || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || trim($vendor) === '') {
            throw new \InvalidArgumentException('A vendor needs a key id, a name and a base64 Ed25519 public key.');
        }
        if (isset($draft->vendors[$keyId])) {
            throw new \RuntimeException('The key ' . $keyId . ' is already listed; a key is never replaced (revoke it and add a new one).');
        }
        $vendors = $draft->vendors;
        $vendors[$keyId] = new VendorKey($keyId, trim($vendor), $raw, false, null);
        $this->write(new RegistryIndex($draft->registry, $draft->serial, $draft->builtAt, $vendors, $draft->packages));
    }

    public function revokeVendor(string $keyId, string $reason): void
    {
        $draft = $this->draft();
        $key = $draft->vendors[$keyId] ?? throw new \RuntimeException('The key ' . $keyId . ' is not listed.');
        $vendors = $draft->vendors;
        $vendors[$keyId] = new VendorKey($keyId, $key->vendor, $key->publicKey, true, trim($reason) === '' ? null : $reason);
        $this->write(new RegistryIndex($draft->registry, $draft->serial, $draft->builtAt, $vendors, $draft->packages));
    }

    /**
     * Adds a signed, reviewed package version.
     *
     * @return array{type: string, slug: string, version: string}
     */
    public function addVersion(string $zip, string $reportFile, \DateTimeImmutable $now): array
    {
        $draft = $this->draft();
        $reportJson = is_file($reportFile) ? (string) file_get_contents($reportFile) : '';
        $report = ReviewReport::fromJson($reportJson);
        if ($report->tool !== PackageReviewer::TOOL) {
            throw new \RuntimeException('The review report was not written by ' . PackageReviewer::TOOL . '.');
        }
        if (!$report->passed()) {
            throw new \RuntimeException('The review has unaccepted findings: the package cannot be published.');
        }
        if ($report->package['archive_sha256'] !== hash_file('sha256', $zip)) {
            throw new \RuntimeException('The review report is for another package file.');
        }

        $work = sys_get_temp_dir() . '/cms-registry-' . bin2hex(random_bytes(8));
        mkdir($work, 0o700, true);
        try {
            $root = PackageArchive::extract($zip, $work);
            $slug = basename($root);
            if (is_file($root . '/plugin.json')) {
                $type = 'plugin';
                $manifest = PluginManifestValidator::load($root)['manifest'] ?? throw new \RuntimeException('The plugin manifest is not valid.');
                [$version, $name, $summary, $capabilities] = [$manifest->version, $manifest->name, $manifest->description, $manifest->capabilities];
                [$cms, $php] = [$manifest->requiresCms, $manifest->requiresPhp];
                $homepage = is_string($manifest->raw['homepage'] ?? null) && str_starts_with($manifest->raw['homepage'], 'https://') ? $manifest->raw['homepage'] : null;
            } else {
                $type = 'theme';
                $manifest = ThemeManifestValidator::load($root)['manifest'] ?? throw new \RuntimeException('The theme manifest is not valid.');
                [$version, $name, $summary, $capabilities] = [$manifest->version, $manifest->name, $manifest->description, []];
                $raw = json_decode((string) file_get_contents($root . '/theme.json'), true);
                $requires = is_array($raw) && is_array($raw['requires'] ?? null) ? $raw['requires'] : [];
                [$cms, $php] = [is_string($requires['cms'] ?? null) ? $requires['cms'] : '*', '*'];
                $homepage = null;
            }
            $checksum = PackageChecksum::of($root);
            if ($report->package['checksum'] !== $checksum || $report->package['slug'] !== $slug || $report->package['version'] !== $version) {
                throw new \RuntimeException('The review report is for other files than this package.');
            }
            $signature = json_decode((string) @file_get_contents($root . '/' . PackageChecksum::SIGNATURE_FILE), true);
            $keyId = is_array($signature) && is_string($signature['key_id'] ?? null) ? $signature['key_id'] : '';
            $vendor = $draft->vendors[$keyId] ?? null;
            if ($vendor === null || $vendor->revoked) {
                throw new \RuntimeException('The package is not signed by a vendor key this registry lists (key "' . $keyId . '").');
            }
            $status = SignatureVerifier::verifyWith([$keyId => $vendor->publicKey], [], $root, $type, $slug, $version, $checksum);
            if (!$status->isVerified()) {
                throw new \RuntimeException('The package signature does not verify (' . ($status->reason ?? $status->status) . ').');
            }
        } finally {
            PackageArchive::remove($work);
        }

        $existing = $draft->package($type, $slug);
        foreach ($existing->versions ?? [] as $listed) {
            if ($listed->version === $version) {
                throw new \RuntimeException(sprintf('%s %s %s is already listed; a published version is never replaced (yank it and publish a new one).', $type, $slug, $version));
            }
        }
        $download = 'packages/' . $type . '/' . $slug . '/' . $slug . '-' . $version . '.zip';
        $review = 'reviews/' . $type . '-' . $slug . '-' . $version;
        foreach ([dirname($this->directory . '/' . $download), $this->directory . '/reviews'] as $folder) {
            if (!is_dir($folder) && !mkdir($folder, 0o755, true)) {
                throw new \RuntimeException('Cannot create ' . $folder . '.');
            }
        }
        if (!copy($zip, $this->directory . '/' . $download) || file_put_contents($this->directory . '/' . $review . '.json', $reportJson) === false) {
            throw new \RuntimeException('Cannot copy the package into the registry.');
        }
        file_put_contents($this->directory . '/' . $review . '.md', PackageReviewer::markdown($report));

        sort($capabilities);
        $entry = new RegistryVersion(
            $version,
            $now,
            $download,
            (int) filesize($zip),
            $report->package['archive_sha256'],
            $checksum,
            $keyId,
            $cms,
            $php,
            $capabilities,
            new \DateTimeImmutable($report->reviewedAt),
            hash('sha256', $reportJson),
            $report->accepted(),
            null,
        );
        $versions = array_merge([$entry], $existing->versions ?? []);
        usort($versions, static fn(RegistryVersion $a, RegistryVersion $b): int => version_compare($b->version, $a->version));
        $packages = $draft->packages;
        $packages[$type . ':' . $slug] = new RegistryPackage($type, $slug, self::localized($name, $slug), self::localized($summary, $slug), $vendor->vendor, $homepage, $versions);
        ksort($packages);
        $this->write(new RegistryIndex($draft->registry, $draft->serial, $draft->builtAt, $draft->vendors, $packages));

        return ['type' => $type, 'slug' => $slug, 'version' => $version];
    }

    public function yank(string $type, string $slug, string $version, string $reason, ?string $severity = null, ?string $advisoryEn = null, ?string $advisoryAr = null, ?string $fixedIn = null): void
    {
        if ($severity !== null && !in_array($severity, Yank::SEVERITIES, true)) {
            throw new \InvalidArgumentException('The severity is low, medium, high or critical.');
        }
        if ($severity !== null && ($advisoryEn === null || trim($advisoryEn) === '')) {
            throw new \InvalidArgumentException('A security advisory needs its English text.');
        }
        $draft = $this->draft();
        $package = $draft->package($type, $slug) ?? throw new \RuntimeException(sprintf('%s %s is not listed.', $type, $slug));
        $versions = $package->versions;
        foreach ($versions as $i => $listed) {
            if ($listed->version !== $version) {
                continue;
            }
            $advisory = $advisoryEn === null || trim($advisoryEn) === '' ? [] : ['en' => $advisoryEn] + ($advisoryAr === null || trim($advisoryAr) === '' ? [] : ['ar' => $advisoryAr]);
            $versions[$i] = new RegistryVersion(
                $listed->version,
                $listed->releasedAt,
                $listed->download,
                $listed->size,
                $listed->archiveSha256,
                $listed->checksum,
                $listed->keyId,
                $listed->requiresCms,
                $listed->requiresPhp,
                $listed->capabilities,
                $listed->reviewedAt,
                $listed->reviewSha256,
                $listed->findingsAccepted,
                new Yank($reason, $severity, $advisory, $fixedIn),
            );
            $packages = $draft->packages;
            $packages[$type . ':' . $slug] = new RegistryPackage($type, $slug, $package->name, $package->summary, $package->vendor, $package->homepage, $versions);
            $this->write(new RegistryIndex($draft->registry, $draft->serial, $draft->builtAt, $draft->vendors, $packages));

            return;
        }

        throw new \RuntimeException(sprintf('%s %s %s is not listed.', $type, $slug, $version));
    }

    /**
     * Signs the draft as the next index: the serial goes up by one.
     *
     * @return RegistryIndex the new index, as a site reads it
     */
    public function build(KeyFile $key, \DateTimeImmutable $now): RegistryIndex
    {
        $draft = $this->draft();
        $json = IndexWriter::json(new RegistryIndex($draft->registry, $draft->serial + 1, $now, $draft->vendors, $draft->packages));
        $index = IndexParser::parse($json, $draft->registry);
        file_put_contents($this->directory . '/index.json.tmp', $json);
        file_put_contents($this->directory . '/index.json.sig.tmp', IndexSignature::create($draft->registry, $json, $key->secretKey));
        if (!IndexSignature::verify($draft->registry, $json, (string) file_get_contents($this->directory . '/index.json.sig.tmp'), $key->publicKey)) {
            throw new \RuntimeException('The signature does not verify with the key file\'s public key.');
        }
        // The index first, then its signature: a site that fetches between the two renames sees a mismatch and keeps its last index.
        rename($this->directory . '/index.json.tmp', $this->directory . '/index.json');
        rename($this->directory . '/index.json.sig.tmp', $this->directory . '/index.json.sig');
        $this->write($index);

        return $index;
    }

    private function draft(): RegistryIndex
    {
        $json = (string) file_get_contents($this->directory . '/draft.json');
        $data = json_decode($json, true);
        $name = is_array($data) && is_string($data['registry'] ?? null) ? $data['registry'] : '';

        return IndexParser::parse($json, $name, true);
    }

    private function write(RegistryIndex $draft): void
    {
        file_put_contents($this->directory . '/draft.json', IndexWriter::json($draft));
    }

    /**
     * @param array<string, string> $texts
     *
     * @return array<string, string>
     */
    private static function localized(array $texts, string $fallback): array
    {
        $en = $texts['en'] ?? (array_values($texts)[0] ?? $fallback);
        $result = ['en' => $en !== '' ? $en : $fallback];
        if (isset($texts['ar']) && $texts['ar'] !== '') {
            $result['ar'] = $texts['ar'];
        }

        return $result;
    }
}
