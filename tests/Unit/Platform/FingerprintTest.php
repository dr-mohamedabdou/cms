<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Platform;

use Cms\Platform\Identity\Fingerprint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Clone detection (Phase 3 exit criterion): the fingerprint ties an identity to
 * one base URL and one database.
 */
#[CoversClass(Fingerprint::class)]
final class FingerprintTest extends TestCase
{
    private const string UUID = '01a249f2-06ad-7834-bf10-95b4e005b892';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function equivalentUrls(): iterable
    {
        yield 'case and trailing slash' => ['https://Example.COM/', 'https://example.com'];
        yield 'default https port' => ['https://example.com:443/portal', 'https://example.com/portal/'];
        yield 'default http port' => ['http://example.com:80', 'http://example.com'];
    }

    #[DataProvider('equivalentUrls')]
    public function testEquivalentUrlsGiveTheSameFingerprint(string $a, string $b): void
    {
        self::assertSame(Fingerprint::compute(self::UUID, $a, 'db'), Fingerprint::compute(self::UUID, $b, 'db'));
    }

    public function testACopyElsewhereHasADifferentFingerprint(): void
    {
        $original = Fingerprint::compute(self::UUID, 'https://example.com', 'site_db');

        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $original);
        self::assertNotSame($original, Fingerprint::compute(self::UUID, 'https://staging.example.com', 'site_db'), 'Different host');
        self::assertNotSame($original, Fingerprint::compute(self::UUID, 'http://example.com', 'site_db'), 'Different scheme');
        self::assertNotSame($original, Fingerprint::compute(self::UUID, 'https://example.com/sub', 'site_db'), 'Different path');
        self::assertNotSame($original, Fingerprint::compute(self::UUID, 'https://example.com', 'copy_db'), 'Different database');
        self::assertNotSame($original, Fingerprint::compute('01a249f2-06ad-7834-bf10-95b4e005b893', 'https://example.com', 'site_db'), 'Different installation');
    }

    public function testRelativeUrlsAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Fingerprint::canonicalUrl('/relative');
    }
}
