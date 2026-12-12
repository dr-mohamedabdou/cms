<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Extension;

use Cms\Extension\ExtensionException;
use Cms\Extension\Package\PackageArchive;
use Cms\Tests\Support\ThemeFixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Hostile zip files must never write outside the target directory, and must
 * be refused before anything is written (ADR-029).
 */
#[CoversClass(PackageArchive::class)]
#[RequiresPhpExtension('zip')]
final class PackageArchiveTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/cms-archive-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/target', 0o777, true);
    }

    protected function tearDown(): void
    {
        ThemeFixtures::remove($this->root);
    }

    public function testAPackageIsExtractedIntoItsFolder(): void
    {
        $zip = $this->zip(['my-plugin/' => null, 'my-plugin/plugin.json' => '{}', 'my-plugin/src/Plugin.php' => '<?php', '__MACOSX/my-plugin/._plugin.json' => 'x', 'my-plugin/.DS_Store' => 'x']);

        $folder = PackageArchive::extract($zip, $this->root . '/target');

        self::assertSame($this->root . '/target/my-plugin', $folder);
        self::assertSame('{}', file_get_contents($folder . '/plugin.json'));
        self::assertFileExists($folder . '/src/Plugin.php');
        self::assertFileDoesNotExist($folder . '/.DS_Store', 'macOS clutter is skipped.');
        self::assertSame(['my-plugin'], array_values(array_diff(scandir($this->root . '/target') ?: [], ['.', '..'])));
    }

    /**
     * @return iterable<string, array{array<string, ?string>, string}>
     */
    public static function hostileArchives(): iterable
    {
        yield 'parent directory' => [['pkg/a.txt' => 'x', 'pkg/../evil.txt' => 'x'], 'extensions.error.archive_path'];
        yield 'leading parent' => [['../evil/a.txt' => 'x'], 'extensions.error.archive_path'];
        yield 'absolute path' => [['/tmp/evil.txt' => 'x'], 'extensions.error.archive_path'];
        yield 'drive letter' => [['C:/evil.txt' => 'x'], 'extensions.error.archive_path'];
        yield 'backslash' => [['pkg\\..\\evil.txt' => 'x'], 'extensions.error.archive_path'];
        yield 'hidden file' => [['pkg/.htaccess' => 'x'], 'extensions.error.archive_path'];
        yield 'current directory' => [['pkg/./a.txt' => 'x'], 'extensions.error.archive_path'];
        yield 'empty segment' => [['pkg//a.txt' => 'x'], 'extensions.error.archive_path'];
        yield 'space' => [['pkg/a b.txt' => 'x'], 'extensions.error.archive_path'];
        yield 'unicode' => [["pkg/\u{202E}txt.php" => 'x'], 'extensions.error.archive_path'];
        yield 'control character' => [["pkg/a\x01.txt" => 'x'], 'extensions.error.archive_path'];
        yield 'too deep' => [[implode('/', array_fill(0, 18, 'd')) . '/a.txt' => 'x'], 'extensions.error.archive_path'];
        yield 'two folders' => [['one/a.txt' => 'x', 'two/b.txt' => 'x'], 'extensions.error.archive_root'];
        yield 'file at the top' => [['a.txt' => 'x'], 'extensions.error.archive_root'];
        yield 'duplicate by case' => [['pkg/A.txt' => 'x', 'pkg/a.txt' => 'y'], 'extensions.error.archive_duplicate'];
        yield 'file and folder' => [['pkg/a' => 'x', 'pkg/a/b.txt' => 'y'], 'extensions.error.archive_duplicate'];
        yield 'only folders' => [['pkg/' => null, 'pkg/sub/' => null], 'extensions.error.archive_empty'];
    }

    /**
     * @param array<string, ?string> $entries
     */
    #[DataProvider('hostileArchives')]
    public function testHostileArchivesAreRefusedBeforeAnythingIsWritten(array $entries, string $key): void
    {
        $this->assertRefused($key, $this->zip($entries));
    }

    public function testSymbolicLinksAreRefused(): void
    {
        $file = $this->root . '/link.zip';
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::CREATE);
        $zip->addFromString('pkg/a.txt', 'x');
        $zip->addFromString('pkg/passwd', '/etc/passwd');
        $zip->setExternalAttributesName('pkg/passwd', \ZipArchive::OPSYS_UNIX, (0o120777 << 16));
        $zip->close();

        $this->assertRefused('extensions.error.archive_link', $file);
    }

    public function testEncryptedEntriesAreRefused(): void
    {
        $file = $this->root . '/encrypted.zip';
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::CREATE);
        $zip->setPassword('secret');
        $zip->addFromString('pkg/a.txt', 'x');
        $zip->setEncryptionName('pkg/a.txt', \ZipArchive::EM_AES_256);
        $zip->close();

        $this->assertRefused('extensions.error.archive_encrypted', $file);
    }

    public function testDecompressionBombsAreRefused(): void
    {
        $file = $this->zip(['pkg/zeros.bin' => str_repeat("\0", PackageArchive::MAX_FILE_BYTES + 1)]);
        self::assertLessThan(1024 * 1024, filesize($file), 'The archive itself is small.');

        $this->assertRefused('extensions.error.archive_too_big', $file);
    }

    public function testSizesAreCountedWhileWriting(): void
    {
        // An archive whose headers claim a 1-byte file that really expands to 21 MiB.
        $file = $this->zip(['pkg/zeros.bin' => str_repeat("\0", PackageArchive::MAX_FILE_BYTES + 1)]);
        $bytes = (string) file_get_contents($file);
        $bytes = self::patchSizes($bytes, "PK\x03\x04", 22);
        $bytes = self::patchSizes($bytes, "PK\x01\x02", 24);
        file_put_contents($file, $bytes);

        try {
            PackageArchive::extract($file, $this->root . '/target');
            self::fail('A lying archive must be refused.');
        } catch (ExtensionException $e) {
            self::assertContains($e->key, ['extensions.error.archive_too_big', 'extensions.error.archive_invalid'], $e->getMessage());
        }
        self::assertLessThanOrEqual(PackageArchive::MAX_FILE_BYTES, (int) @filesize($this->root . '/target/pkg/zeros.bin'));
    }

    public function testTooManyFilesAreRefused(): void
    {
        $entries = [];
        for ($i = 0; $i <= PackageArchive::MAX_FILES; $i++) {
            $entries['pkg/f' . $i . '.txt'] = 'x';
        }

        $this->assertRefused('extensions.error.archive_too_many', $this->zip($entries));
    }

    public function testFilesThatAreNotZipArchivesAreRefused(): void
    {
        file_put_contents($this->root . '/fake.zip', '<?php echo 1;');
        $this->assertRefused('extensions.error.archive_invalid', $this->root . '/fake.zip');

        file_put_contents($this->root . '/empty.zip', '');
        $this->assertRefused('extensions.error.archive_invalid', $this->root . '/empty.zip');
    }

    private function assertRefused(string $key, string $file): void
    {
        try {
            PackageArchive::extract($file, $this->root . '/target');
            self::fail('Expected ' . $key);
        } catch (ExtensionException $e) {
            self::assertSame($key, $e->key, $e->getMessage());
        }
        self::assertSame([], array_values(array_diff(scandir($this->root . '/target') ?: [], ['.', '..'])), 'Nothing is written.');
        self::assertFileDoesNotExist($this->root . '/evil.txt');
        self::assertFileDoesNotExist(sys_get_temp_dir() . '/evil.txt');
    }

    /**
     * @param array<string, ?string> $entries name => contents; null for a folder
     */
    private function zip(array $entries): string
    {
        $file = $this->root . '/' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($file, \ZipArchive::CREATE));
        foreach ($entries as $name => $contents) {
            $contents === null ? $zip->addEmptyDir(rtrim($name, '/')) : $zip->addFromString($name, $contents);
            if ($contents !== null && $zip->locateName($name) === false) {
                // libzip may normalise a name when adding it: write it as given.
                $zip->renameName((string) $zip->getNameIndex($zip->numFiles - 1), $name);
            }
        }
        self::assertTrue($zip->close());

        return $file;
    }

    /** Sets the uncompressed size after every occurrence of a header signature to 1. */
    private static function patchSizes(string $bytes, string $signature, int $offset): string
    {
        $position = 0;
        while (($position = strpos($bytes, $signature, $position)) !== false) {
            $bytes = substr_replace($bytes, pack('V', 1), $position + $offset, 4);
            $position += 4;
        }

        return $bytes;
    }
}
