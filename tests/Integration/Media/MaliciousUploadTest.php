<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Media;

use Cms\Contracts\Validation\ValidationException;
use Cms\Media\MediaQuery;
use Cms\Media\MediaRepository;
use Cms\Media\MediaStorage;
use Cms\Tests\Support\MediaFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Phase 7 exit criterion: a malicious upload corpus is rejected (ADR-026).
 * Each file must be refused with the expected reason, and nothing may be left
 * on disk or in the database.
 */
#[Group('integration')]
final class MaliciousUploadTest extends MediaTestCase
{
    private const string PHP = "<?php system(\$_GET['c']); ?>";

    /**
     * @return iterable<string, array{0: string, 1: \Closure(): string, 2: string}>
     */
    public static function corpus(): iterable
    {
        $php = static fn(): string => self::PHP;
        yield 'PHP script with a .php name' => ['shell.php', $php, 'validation.media.extension'];
        yield 'PHP script named .phtml' => ['shell.phtml', $php, 'validation.media.extension'];
        yield 'PHP archive' => ['shell.phar', $php, 'validation.media.extension'];
        yield 'Apache configuration' => ['.htaccess', static fn(): string => "AddType application/x-httpd-php .jpg\n", 'validation.media.extension'];
        yield 'valid image with a .php name' => ['image.php', static fn(): string => MediaFixtures::png(), 'validation.media.extension'];
        yield 'PHP script disguised as a JPEG' => ['shell.jpg', $php, 'validation.media.mismatch'];
        yield 'double extension with a PHP body' => ['shell.php.jpg', $php, 'validation.media.mismatch'];
        yield 'null byte in the name' => ["shell.php\0.jpg", $php, 'validation.media.mismatch'];
        yield 'path traversal to a PHP file' => ['../../config/app.php', $php, 'validation.media.extension'];
        yield 'GIF header followed by PHP (read as an absurd size)' => ['shell.gif', static fn(): string => 'GIF89a' . self::PHP, 'validation.media.image_too_large'];
        yield 'GIF header with a small size followed by PHP' => ['shell.gif', static fn(): string => 'GIF89a' . pack('vv', 2, 2) . self::PHP, 'validation.media.image'];
        yield 'HTML page' => ['page.html', static fn(): string => '<html><body><script>alert(1)</script></body></html>', 'validation.media.extension'];
        yield 'HTML disguised as text' => ['notes.txt', static fn(): string => "<!DOCTYPE html>\n<html><head><script>alert(document.cookie)</script></head><body></body></html>\n", 'validation.media.mismatch'];
        yield 'HTML disguised as a PDF' => ['report.pdf', static fn(): string => '<html><script>alert(1)</script></html>', 'validation.media.mismatch'];
        yield 'SVG with a script' => ['logo.svg', static fn(): string => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'validation.media.extension'];
        yield 'SVG disguised as a PNG' => ['logo.png', static fn(): string => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>', 'validation.media.mismatch'];
        yield 'Windows executable' => ['setup.exe', static fn(): string => 'MZ' . str_repeat("\0", 64), 'validation.media.extension'];
        yield 'executable disguised as a PDF' => ['invoice.pdf', static fn(): string => 'MZ' . str_repeat("\0", 64) . 'This program cannot be run in DOS mode', 'validation.media.mismatch'];
        yield 'ZIP archive' => ['files.zip', static fn(): string => MediaFixtures::zip(['evil.php' => self::PHP]), 'validation.media.extension'];
        yield 'ZIP with a PHP file disguised as DOCX' => ['letter.docx', static fn(): string => MediaFixtures::zip(['evil.php' => self::PHP]), 'validation.media.mismatch'];
        yield 'image claiming 50000 × 50000 pixels' => ['bomb.png', static fn(): string => MediaFixtures::pngClaiming(50000, 50000), 'validation.media.image_too_large'];
        yield 'truncated JPEG' => ['broken.jpg', static fn(): string => substr(MediaFixtures::jpeg(), 0, 40), 'validation.media.image'];
        yield 'PNG renamed as JPEG' => ['photo.jpg', static fn(): string => MediaFixtures::png(), 'validation.media.mismatch'];
        yield 'binary data as CSV' => ['data.csv', static fn(): string => "id,name\n1,\0\x01\x02\xFF", 'validation.media.mismatch'];
        yield 'text in another encoding' => ['notes.txt', static fn(): string => "caf\xE9 cr\xE8me\n", 'validation.media.mismatch'];
        yield 'MP3 that is a PDF' => ['song.mp3', static fn(): string => MediaFixtures::pdf(), 'validation.media.mismatch'];
        yield 'empty file' => ['empty.pdf', static fn(): string => '', 'validation.media.empty'];
        yield 'no extension' => ['README', static fn(): string => "hello\n", 'validation.media.extension'];
    }

    /**
     * @param \Closure(): string $bytes
     */
    #[DataProvider('corpus')]
    public function testTheFileIsRejected(string $name, \Closure $bytes, string $error): void
    {
        try {
            $this->upload($name, $bytes());
            self::fail('The upload was accepted.');
        } catch (ValidationException $e) {
            self::assertSame(['file' => $error], $e->errors);
        }
        self::assertSame([], $this->filesOnDisk(), 'Nothing is left on disk.');
        self::assertSame(0, $this->app->make(MediaRepository::class)->list(new MediaQuery())['total']);
    }

    public function testAnOversizedFileIsRejected(): void
    {
        $bytes = MediaFixtures::pdf() . str_repeat('%', 30 * 1024 * 1024);
        try {
            $this->upload('huge.pdf', $bytes);
            self::fail('The upload was accepted.');
        } catch (ValidationException $e) {
            self::assertSame(['file' => 'validation.media.too_large'], $e->errors);
        }
        self::assertSame([], $this->filesOnDisk());
    }

    public function testAPolyglotImageIsStrippedOfItsPayloadAndMetadata(): void
    {
        $bytes = MediaFixtures::jpeg(64, 48, "MM\0*\0\0\0\x08GPSLatitude 51.5N camera serial 1234") . self::PHP;
        $item = $this->upload('../../public/holiday.JPG', $bytes);

        self::assertSame('holiday.JPG', $item->originalName, 'Directories are dropped from the name.');
        self::assertTrue(MediaStorage::isValidPath($item->path));
        self::assertStringEndsWith('.jpg', $item->path);
        self::assertStringNotContainsString('holiday', $item->path, 'The stored name is random.');
        $stored = (string) file_get_contents($this->stored($item));
        self::assertStringStartsWith("\xFF\xD8\xFF", $stored);
        self::assertStringNotContainsString('<?php', $stored, 'Re-encoding drops appended data.');
        self::assertStringNotContainsString('GPSLatitude', $stored, 'Re-encoding drops EXIF data.');
        self::assertStringNotContainsString('Exif', $stored);
        self::assertSame(hash('sha256', $stored), $item->checksum);
        self::assertSame([64, 48], [$item->width, $item->height]);
    }
}
