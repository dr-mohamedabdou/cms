<?php

declare(strict_types=1);

namespace Cms\Backup\Format;

/**
 * Writes a .cmsbak file (see BackupFormat). Records are buffered into
 * blocks of about 1 MiB, compressed and, with a passphrase, encrypted.
 *
 * @internal
 */
final class BackupWriter
{
    /** @var resource */
    private $handle;
    private string $buffer = '';
    private \HashContext $hash;
    private int $records = 0;
    private ?string $state = null;
    private bool $closed = false;

    public function __construct(private readonly string $path, #[\SensitiveParameter] ?string $passphrase = null)
    {
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            throw new \RuntimeException('The backup file cannot be created.');
        }
        @chmod($path, 0o600);
        $this->handle = $handle;
        $this->hash = hash_init('sha256');
        $header = ['format' => BackupFormat::VERSION, 'encrypted' => $passphrase !== null];
        if ($passphrase !== null) {
            if ($passphrase === '') {
                throw new \InvalidArgumentException('An empty passphrase cannot encrypt a backup.');
            }
            $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
            $ops = SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE;
            $mem = SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE;
            $key = BackupFormat::key($passphrase, $salt, $ops, $mem);
            [$state, $streamHeader] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
            sodium_memzero($key);
            if (!is_string($state) || !is_string($streamHeader)) {
                throw new \RuntimeException('The encryption stream cannot be started.');
            }
            $this->state = $state;
            $header['kdf'] = ['alg' => 'argon2id13', 'salt' => base64_encode($salt), 'ops' => $ops, 'mem' => $mem];
            $header['stream'] = base64_encode($streamHeader);
        }
        $this->write(BackupFormat::MAGIC . json_encode($header, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
    }

    public function record(string $kind, string $payload): void
    {
        if ($this->closed || $kind === BackupFormat::TRAILER || !in_array($kind, BackupFormat::KINDS, true)) {
            throw new \LogicException('Invalid backup record.');
        }
        if (strlen($payload) > BackupFormat::MAX_FRAME - 5) {
            throw new \LengthException('A backup record is too large.');
        }
        $record = $kind . pack('N', strlen($payload)) . $payload;
        hash_update($this->hash, $record);
        $this->records++;
        $this->buffer .= $record;
        if (strlen($this->buffer) >= BackupFormat::BLOCK_SIZE) {
            $this->flush(false);
        }
    }

    /**
     * @param array<mixed> $data
     */
    public function json(string $kind, array $data): void
    {
        $this->record($kind, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** Writes the trailer and closes the file. */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $trailer = json_encode(['records' => $this->records, 'sha256' => hash_final($this->hash)], JSON_THROW_ON_ERROR);
        $this->buffer .= BackupFormat::TRAILER . pack('N', strlen($trailer)) . $trailer;
        $this->flush(true);
        $this->closed = true;
        if (!fflush($this->handle) || !fclose($this->handle)) {
            throw new \RuntimeException('The backup file cannot be written.');
        }
        if ($this->state !== null) {
            sodium_memzero($this->state);
        }
    }

    /** Closes and removes a partial file after a failure. */
    public function abort(): void
    {
        if (!$this->closed) {
            $this->closed = true;
            @fclose($this->handle);
        }
        @unlink($this->path);
    }

    private function flush(bool $final): void
    {
        while ($this->buffer !== '' || $final) {
            $block = substr($this->buffer, 0, BackupFormat::BLOCK_SIZE);
            $this->buffer = (string) substr($this->buffer, strlen($block));
            $last = $final && $this->buffer === '';
            $data = gzdeflate($block, 6);
            if ($data === false) {
                throw new \RuntimeException('The backup cannot be compressed.');
            }
            if ($this->state !== null) {
                $data = sodium_crypto_secretstream_xchacha20poly1305_push($this->state, $data, '', $last ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
            }
            $this->write(pack('N', strlen($data)) . $data);
            if ($last || (!$final && strlen($this->buffer) < BackupFormat::BLOCK_SIZE)) {
                return;
            }
        }
    }

    private function write(string $bytes): void
    {
        $length = strlen($bytes);
        for ($written = 0; $written < $length;) {
            $result = fwrite($this->handle, substr($bytes, $written));
            if ($result === false || $result === 0) {
                throw new \RuntimeException('The backup file cannot be written (is the disk full?).');
            }
            $written += $result;
        }
    }

    public function __destruct()
    {
        if (!$this->closed) {
            $this->abort();
        }
    }
}
