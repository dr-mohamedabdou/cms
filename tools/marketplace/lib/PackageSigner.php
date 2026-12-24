<?php

declare(strict_types=1);

namespace Cms\Tools\Marketplace;

use Cms\Extension\Package\PackageChecksum;
use Cms\Extension\Plugin\ManifestValidator as PluginManifestValidator;
use Cms\Theme\ManifestValidator as ThemeManifestValidator;
use Cms\Tools\Release\KeyFile;

/**
 * Signs a plugin or theme folder with a vendor key (ADR-029's
 * `cms-package-v1` signature, written to signature.json) and zips it.
 * Vendor tooling: the secret key stays with the vendor.
 */
final class PackageSigner
{
    private function __construct() {}

    /**
     * @return array{slug: string, version: string, checksum: string}
     */
    public static function sign(string $directory, string $type, KeyFile $key, string $out): array
    {
        $directory = rtrim($directory, '/');
        $slug = basename($directory);
        if ($type === 'plugin') {
            $result = PluginManifestValidator::load($directory);
            $version = $result['manifest']?->version;
        } elseif ($type === 'theme') {
            $result = ThemeManifestValidator::load($directory);
            $version = $result['manifest']?->version;
        } else {
            throw new \InvalidArgumentException('The type is plugin or theme.');
        }
        if ($version === null) {
            throw new \RuntimeException('The manifest is not valid: ' . json_encode($result['errors'], JSON_UNESCAPED_SLASHES));
        }
        $checksum = PackageChecksum::of($directory);
        $signature = $key->sign(PackageChecksum::signedMessage($type, $slug, $version, $checksum));
        file_put_contents($directory . '/' . PackageChecksum::SIGNATURE_FILE, $signature);
        PackageZip::create($directory, $slug, $out);

        return ['slug' => $slug, 'version' => $version, 'checksum' => $checksum];
    }
}
