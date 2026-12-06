<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Auth;

use Cms\Auth\Totp\QrCodeSvg;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(QrCodeSvg::class)]
final class QrCodeSvgTest extends TestCase
{
    public function testProducesASquareSvgDataUriWithFinderPatterns(): void
    {
        $uri = QrCodeSvg::dataUri('otpauth://totp/Site:a%40example.test?secret=GEZDGNBVGY3TQOJQ&issuer=Site');

        self::assertStringStartsWith('data:image/svg+xml;base64,', $uri);
        $svg = base64_decode(substr($uri, strlen('data:image/svg+xml;base64,')), true);
        self::assertIsString($svg);
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($svg), 'Well-formed SVG');
        $root = $document->documentElement;
        self::assertNotNull($root);
        self::assertSame('svg', $root->nodeName);
        self::assertMatchesRegularExpression('/^0 0 (\d+) \1$/D', $root->getAttribute('viewBox'));
        // The top-left finder pattern starts at the quiet zone (4 modules in).
        self::assertStringContainsString('M4 4h1v1h-1z', $svg);
        self::assertStringNotContainsString('script', $svg);
    }

    public function testDifferentContentGivesADifferentCode(): void
    {
        self::assertNotSame(QrCodeSvg::dataUri('a'), QrCodeSvg::dataUri('b'));
    }
}
