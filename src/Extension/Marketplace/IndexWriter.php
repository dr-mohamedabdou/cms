<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

/**
 * Writes a registry index (ADR-044) as the JSON IndexParser reads: used by
 * the registry tools and by tests. Parsing what this writes gives back an
 * equal index.
 */
final class IndexWriter
{
    private function __construct() {}

    public static function json(RegistryIndex $index): string
    {
        $vendors = [];
        foreach ($index->vendors as $keyId => $key) {
            $vendors[$keyId] = ['vendor' => $key->vendor, 'public_key' => base64_encode($key->publicKey), 'revoked' => $key->revoked]
                + ($key->revokedReason === null ? [] : ['revoked_reason' => $key->revokedReason]);
        }
        $packages = [];
        foreach ($index->packages as $package) {
            $packages[] = [
                'type' => $package->type,
                'slug' => $package->slug,
                'name' => $package->name,
                'summary' => $package->summary,
                'vendor' => $package->vendor,
            ] + ($package->homepage === null ? [] : ['homepage' => $package->homepage]) + [
                'versions' => array_map(self::version(...), $package->versions),
            ];
        }

        return json_encode([
            'format' => RegistryIndex::FORMAT,
            'registry' => $index->registry,
            'serial' => $index->serial,
            'built_at' => self::time($index->builtAt),
            'vendors' => $vendors === [] ? new \stdClass() : $vendors,
            'packages' => $packages,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    public static function time(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * @return array<string, mixed>
     */
    private static function version(RegistryVersion $version): array
    {
        $entry = [
            'version' => $version->version,
            'released_at' => self::time($version->releasedAt),
            'download' => $version->download,
            'size' => $version->size,
            'archive_sha256' => $version->archiveSha256,
            'checksum' => $version->checksum,
            'key_id' => $version->keyId,
            'requires' => ['cms' => $version->requiresCms, 'php' => $version->requiresPhp],
            'capabilities' => $version->capabilities,
            'review' => [
                'reviewed_at' => self::time($version->reviewedAt),
                'report_sha256' => $version->reviewSha256,
                'findings_accepted' => $version->findingsAccepted,
            ],
        ];
        $yank = $version->yank;
        if ($yank !== null) {
            $entry['yanked'] = ['reason' => $yank->reason]
                + ($yank->severity === null ? [] : ['severity' => $yank->severity])
                + ($yank->advisory === [] ? [] : ['advisory' => $yank->advisory])
                + ($yank->fixedIn === null ? [] : ['fixed_in' => $yank->fixedIn]);
        }

        return $entry;
    }
}
