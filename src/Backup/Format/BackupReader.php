<?php

declare(strict_types=1);

namespace Cms\Backup\Format;

/**
 * Reads a .cmsbak file record by record, checking every frame, the record
 * count and the SHA-256 in the trailer. A file that ends early, has bytes
 * after the trailer or does not decrypt is refused.
 *
 * @internal
 */
final class BackupReader
{
    /** @var array{format: int, encrypted: bool} */
    public readonly array $header;

    /** @var resource */
    private $handle;
    private ?string $state = null;
    private bool $finalSeen = false;

    public function __construct(string $path, #[\SensitiveParameter] ?string $passphrase = null)
    {
        $handle = is_file($path) ? @fopen($path, 'rb') : false;
        if ($handle === false) {
            throw new BackupFormatException('backups.error.missing_file', 'The backup file cannot be opened.');
        }
        $this->handle = $handle;
        if (fread($handle, strlen(BackupFormat::MAGIC)) !== BackupFormat::MAGIC) {
            throw new BackupFormatException('backups.error.not_backup', 'This is not a CMS backup file.');
        }
        $line = fgets($handle, 4096);
        $header = is_string($line) ? json_decode($line, true) : null;
        if (!is_array($header) || ($header['format'] ?? null) !== BackupFormat::VERSION || !is_bool($header['encrypted'] ?? null)) {
            throw new BackupFormatException('backups.error.format', 'The backup format is not supported.');
        }
        $this->header = ['format' => BackupFormat::VERSION, 'encrypted' => $header['encrypted']];
        if ($header['encrypted']) {
            if ($passphrase === null || $passphrase === '') {
                throw new BackupFormatException('backups.error.passphrase_required', 'This backup is encrypted: a passphrase is needed.');
            }
            $kdf = is_array($header['kdf'] ?? null) ? $header['kdf'] : [];
            $salt = base64_decode(is_string($kdf['salt'] ?? null) ? $kdf['salt'] : '', true);
            $stream = base64_decode(is_string($header['stream'] ?? null) ? $header['stream'] : '', true);
            $ops = $kdf['ops'] ?? null;
            $mem = $kdf['mem'] ?? null;
            if (($kdf['alg'] ?? null) !== 'argon2id13' || !is_string($salt) || strlen($salt) !== SODIUM_CRYPTO_PWHASH_SALTBYTES
                || !is_string($stream) || strlen($stream) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES
                || !is_int($ops) || !is_int($mem) || $ops < 1 || $ops > 16 || $mem < 8192 || $mem > 1024 * 1024 * 1024) {
                throw new BackupFormatException('backups.error.format', 'The encryption header is invalid.');
            }
            $key = BackupFormat::key($passphrase, $salt, $ops, $mem);
            $this->state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($stream, $key);
            sodium_memzero($key);
        }
    }

    public function encrypted(): bool
    {
        return $this->header['encrypted'];
    }

    /**
     * Every record before the trailer, in order. The trailer is checked when
     * the generator finishes, so a consumer must read to the end before it
     * trusts what it read.
     *
     * @return \Generator<int, array{0: string, 1: string}>
     */
    public function records(): \Generator
    {
        $hash = hash_init('sha256');
        $count = 0;
        $buffer = '';
        $offset = 0;
        while (true) {
            if (strlen($buffer) - $offset < 5) {
                $block = $this->nextBlock();
                if ($block === null) {
                    throw new BackupFormatException('backups.error.truncated', 'The backup ends before its trailer.');
                }
                $buffer = substr($buffer, $offset) . $block;
                $offset = 0;
                continue;
            }
            $kind = $buffer[$offset];
            $length = unpack('N', substr($buffer, $offset + 1, 4));
            $length = is_array($length) && is_int($length[1] ?? null) ? $length[1] : -1;
            if (!in_array($kind, BackupFormat::KINDS, true) || $length < 0 || $length > BackupFormat::MAX_FRAME) {
                throw new BackupFormatException('backups.error.corrupt', 'The backup contains an invalid record.');
            }
            if (strlen($buffer) - $offset < 5 + $length) {
                $block = $this->nextBlock();
                if ($block === null) {
                    throw new BackupFormatException('backups.error.truncated', 'The backup ends inside a record.');
                }
                $buffer = substr($buffer, $offset) . $block;
                $offset = 0;
                continue;
            }
            $record = substr($buffer, $offset, 5 + $length);
            $payload = substr($record, 5);
            $offset += 5 + $length;
            if ($kind === BackupFormat::TRAILER) {
                $trailer = json_decode($payload, true);
                if (!is_array($trailer) || ($trailer['records'] ?? null) !== $count || !is_string($trailer['sha256'] ?? null)
                    || !hash_equals($trailer['sha256'], hash_final($hash))) {
                    throw new BackupFormatException('backups.error.corrupt', 'The backup checksum does not match.');
                }
                if ($offset !== strlen($buffer) || $this->nextBlock() !== null || ($this->state !== null && !$this->finalSeen)) {
                    throw new BackupFormatException('backups.error.corrupt', 'The backup has data after its trailer.');
                }

                return;
            }
            hash_update($hash, $record);
            $count++;
            if ($offset > BackupFormat::BLOCK_SIZE) {
                $buffer = substr($buffer, $offset);
                $offset = 0;
            }
            yield [$kind, $payload];
        }
    }

    /** Reads every record and checks the trailer. */
    public function verify(): int
    {
        $count = 0;
        foreach ($this->records() as $_) {
            $count++;
        }

        return $count;
    }

    private function nextBlock(): ?string
    {
        $prefix = fread($this->handle, 4);
        if ($prefix === '' || $prefix === false) {
            return null;
        }
        if ($this->finalSeen) {
            throw new BackupFormatException('backups.error.corrupt', 'The backup has data after its final block.');
        }
        $length = strlen($prefix) === 4 ? unpack('N', $prefix) : false;
        $length = is_array($length) && is_int($length[1] ?? null) ? $length[1] : -1;
        if ($length < 1 || $length > BackupFormat::MAX_FRAME) {
            throw new BackupFormatException('backups.error.corrupt', 'The backup contains an invalid block.');
        }
        $data = '';
        while (($remaining = $length - strlen($data)) > 0 && !feof($this->handle)) {
            $chunk = fread($this->handle, $remaining);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        if (strlen($data) !== $length) {
            throw new BackupFormatException('backups.error.truncated', 'The backup ends inside a block.');
        }
        if ($this->state !== null) {
            $opened = sodium_crypto_secretstream_xchacha20poly1305_pull($this->state, $data);
            if ($opened === false) {
                throw new BackupFormatException('backups.error.decrypt', 'The backup cannot be decrypted: wrong passphrase, or the file was altered.');
            }
            [$plain, $tag] = $opened;
            if (!is_string($plain)) {
                throw new BackupFormatException('backups.error.decrypt', 'The backup cannot be decrypted.');
            }
            $data = $plain;
            $this->finalSeen = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
        }
        $inflated = @gzinflate($data, BackupFormat::MAX_FRAME);
        if ($inflated === false) {
            throw new BackupFormatException('backups.error.corrupt', 'A backup block cannot be decompressed.');
        }

        return $inflated;
    }

    public function __destruct()
    {
        @fclose($this->handle);
        if ($this->state !== null) {
            sodium_memzero($this->state);
        }
    }
}
