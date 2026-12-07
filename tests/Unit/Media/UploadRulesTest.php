<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Media;

use Cms\Foundation\Config\Config;
use Cms\Media\MediaConfig;
use Cms\Media\MediaStorage;
use Cms\Media\Upload\FileTypes;
use Cms\Media\Upload\UploadValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UploadRulesTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function names(): iterable
    {
        yield 'plain' => ['report.pdf', 'report.pdf'];
        yield 'Unix directories' => ['../../etc/passwd.txt', 'passwd.txt'];
        yield 'Windows directories' => ['C:\\Users\\me\\photo.jpg', 'photo.jpg'];
        yield 'null byte' => ["shell.php\0.jpg", 'shell.php.jpg'];
        yield 'bidi override' => ["invoice\u{202E}fdp.exe", 'invoicefdp.exe'];
        yield 'trailing dots and spaces' => ['notes.txt. . ', 'notes.txt'];
        yield 'Arabic' => ['تقرير ٢٠٢٦.pdf', 'تقرير ٢٠٢٦.pdf'];
        yield 'empty' => ['../', 'file'];
        yield 'invalid UTF-8' => ["caf\xE9.txt", 'caf?.txt'];
    }

    #[DataProvider('names')]
    public function testDisplayNamesAreSafe(string $name, string $expected): void
    {
        self::assertSame($expected, UploadValidator::displayName($name));
    }

    public function testLongNamesKeepTheirExtension(): void
    {
        $name = UploadValidator::displayName(str_repeat('a', 300) . '.pdf');
        self::assertSame(255, mb_strlen($name));
        self::assertStringEndsWith('.pdf', $name);
    }

    public function testExtensions(): void
    {
        self::assertSame('jpg', UploadValidator::extension('Photo.JPG'));
        self::assertSame('jpg', UploadValidator::extension('shell.php.jpg'));
        self::assertNull(UploadValidator::extension('README'));
        self::assertNull(UploadValidator::extension('archive.tar.gz2-x'));
    }

    public function testStoredPathsHaveOneStrictForm(): void
    {
        self::assertTrue(MediaStorage::isValidPath('2026/12/' . str_repeat('a1', 16) . '.jpg'));
        self::assertTrue(MediaStorage::isValidPath('2026/12/' . str_repeat('a1', 16) . '.thumb.webp'));
        foreach (['../2026/12/x.jpg', '2026/12/' . str_repeat('a1', 16) . '.php/.jpg', '/etc/passwd', '2026/12/' . str_repeat('a1', 16) . ".jpg\n", '2026/12/name.jpg'] as $path) {
            self::assertFalse(MediaStorage::isValidPath($path), $path);
        }
        self::assertSame('2026/12/abc.thumb.webp', MediaStorage::variantPath('2026/12/abc.png', 'thumb', 'webp'));
    }

    public function testConfigurationCanOnlyNarrowTheAllowList(): void
    {
        $config = new MediaConfig(new Config(['media' => [
            'allowed_extensions' => ['pdf', 'svg', 'php', 'html', 'JPG'],
            'variants' => ['thumb' => 200, 'Bad Name' => 400, 'huge' => 99999, 'small' => 100],
            'max_image_pixels' => PHP_INT_MAX,
        ]]));

        self::assertSame(['pdf', 'jpg'], array_keys($config->types));
        self::assertSame(['small' => 100, 'thumb' => 200], $config->variants);
        self::assertSame(100_000_000, $config->maxImagePixels);
        self::assertArrayNotHasKey('svg', FileTypes::all(), 'SVG cannot be enabled (ADR-026).');
        self::assertSame('.pdf,.jpg', $config->accept());
    }
}
