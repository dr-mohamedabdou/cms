<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Backup;

use Cms\Backup\Format\BackupFormat;
use Cms\Backup\Format\BackupFormatException;
use Cms\Backup\Format\BackupReader;
use Cms\Backup\Format\BackupWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BackupFormatTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/cms-backup-format-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function modes(): iterable
    {
        yield 'plain' => [null];
        yield 'encrypted' => ['correct horse battery staple'];
    }

    #[DataProvider('modes')]
    public function testRecordsRoundTripAcrossBlocks(?string $passphrase): void
    {
        $records = $this->sample();
        $file = $this->write($records, $passphrase);

        $reader = new BackupReader($file, $passphrase);
        self::assertSame($passphrase !== null, $reader->encrypted());
        self::assertSame($records, iterator_to_array($reader->records(), false));
        if ($passphrase !== null) {
            self::assertStringNotContainsString('secret-row', (string) file_get_contents($file));
        }
    }

    public function testEncryptedBackupsNeedTheRightPassphrase(): void
    {
        $file = $this->write($this->sample(), 'right passphrase');

        $this->assertRefused('backups.error.passphrase_required', fn() => new BackupReader($file));
        $this->assertRefused('backups.error.decrypt', fn() => (new BackupReader($file, 'wrong passphrase'))->verify());
    }

    #[DataProvider('modes')]
    public function testTruncationAndTamperingAreDetected(?string $passphrase): void
    {
        $file = $this->write($this->sample(), $passphrase);
        $bytes = (string) file_get_contents($file);

        foreach ([strlen($bytes) - 1, strlen($bytes) - 40, (int) (strlen($bytes) / 2)] as $cut) {
            file_put_contents($file, substr($bytes, 0, $cut));
            $this->assertRefusedAny(fn() => (new BackupReader($file, $passphrase))->verify(), 'cut at ' . $cut);
        }

        $flipped = $bytes;
        $position = (int) (strlen($bytes) * 0.6);
        $flipped[$position] = chr(ord($flipped[$position]) ^ 0x01);
        file_put_contents($file, $flipped);
        $this->assertRefusedAny(fn() => (new BackupReader($file, $passphrase))->verify(), 'flipped bit');

        file_put_contents($file, $bytes . "\x00\x00\x00\x05extra");
        $this->assertRefusedAny(fn() => (new BackupReader($file, $passphrase))->verify(), 'appended data');
    }

    public function testAPlainBackupWithAForgedTrailerIsRefused(): void
    {
        $file = $this->dir . '/forged.cmsbak';
        $body = BackupFormat::MANIFEST . pack('N', 2) . '{}';
        $trailer = json_encode(['records' => 1, 'sha256' => str_repeat('0', 64)]);
        $stream = $body . BackupFormat::TRAILER . pack('N', strlen((string) $trailer)) . $trailer;
        $block = (string) gzdeflate($stream);
        file_put_contents($file, BackupFormat::MAGIC . '{"format":1,"encrypted":false}' . "\n" . pack('N', strlen($block)) . $block);

        $this->assertRefused('backups.error.corrupt', fn() => (new BackupReader($file))->verify());
    }

    public function testOtherFilesAreRefused(): void
    {
        $file = $this->dir . '/other.cmsbak';
        file_put_contents($file, "PK\x03\x04 not a backup");
        $this->assertRefused('backups.error.not_backup', fn() => new BackupReader($file));
        file_put_contents($file, BackupFormat::MAGIC . '{"format":99,"encrypted":false}' . "\n");
        $this->assertRefused('backups.error.format', fn() => new BackupReader($file));
        $this->assertRefused('backups.error.missing_file', fn() => new BackupReader($this->dir . '/none.cmsbak'));
    }

    public function testAnAbortedWriteLeavesNoFile(): void
    {
        $file = $this->dir . '/aborted.cmsbak';
        $writer = new BackupWriter($file);
        $writer->record(BackupFormat::MANIFEST, '{}');
        $writer->abort();
        self::assertFileDoesNotExist($file);
        self::assertSame(0o600, fileperms($this->write([[BackupFormat::MANIFEST, '{}']], null)) & 0o777);
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function sample(): array
    {
        $records = [[BackupFormat::MANIFEST, '{"type":"database"}']];
        for ($i = 0; $i < 30; $i++) {
            // Incompressible random data forces several blocks.
            $records[] = [BackupFormat::DATA, random_bytes(100_000)];
        }
        $records[] = [BackupFormat::ROWS, 'secret-row'];
        $records[] = [BackupFormat::FILE_END, ''];

        return $records;
    }

    /**
     * @param list<array{0: string, 1: string}> $records
     */
    private function write(array $records, ?string $passphrase): string
    {
        $file = $this->dir . '/' . bin2hex(random_bytes(4)) . '.cmsbak';
        $writer = new BackupWriter($file, $passphrase);
        foreach ($records as [$kind, $payload]) {
            $writer->record($kind, $payload);
        }
        $writer->close();

        return $file;
    }

    private function assertRefused(string $key, callable $action): void
    {
        try {
            $action();
            self::fail('Expected ' . $key);
        } catch (BackupFormatException $e) {
            self::assertSame($key, $e->key);
        }
    }

    private function assertRefusedAny(callable $action, string $case): void
    {
        try {
            $action();
            self::fail('Not detected: ' . $case);
        } catch (BackupFormatException) {
            $this->addToAssertionCount(1);
        }
    }
}
