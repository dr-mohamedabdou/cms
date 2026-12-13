<?php

declare(strict_types=1);

namespace Cms\Install;

use Cms\Foundation\Paths;

/**
 * The web installer's one-time token (ADR-031, closing the ADR-022 risk).
 *
 * The first installer request writes 32 random bytes, hex-encoded, to
 * storage/install-token.txt (outside the web root, mode 0600). The form asks
 * for it, so only someone who can read the server's files can install;
 * the file is removed once installation succeeds. At 256 bits it cannot be
 * guessed, so no attempt counter is needed (there is no database yet to
 * keep one in). The console installer does not use it.
 *
 * @internal
 */
final readonly class InstallToken
{
    public const string FILE = 'install-token.txt';

    public function __construct(private Paths $paths) {}

    /** Where the operator finds the token, relative to the site root. */
    public function displayPath(): string
    {
        return 'storage/' . self::FILE;
    }

    /**
     * Creates the token file unless it exists. Returns false when it cannot
     * be written (the requirements check reports an unwritable storage folder).
     */
    public function ensure(): bool
    {
        $path = $this->path();
        if (is_file($path) && $this->read() !== null) {
            return true;
        }
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0o750, true) && !is_dir($directory)) {
            return false;
        }
        $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temporary, bin2hex(random_bytes(32)) . "\n", LOCK_EX) === false) {
            return false;
        }
        @chmod($temporary, 0o600);
        // Another request may have created it meanwhile: keep the first one.
        if (is_file($path) && $this->read() !== null) {
            @unlink($temporary);

            return true;
        }

        return @rename($temporary, $path);
    }

    public function matches(string $candidate): bool
    {
        $token = $this->read();
        $candidate = strtolower(trim($candidate));

        return $token !== null && preg_match('/^[0-9a-f]{64}$/D', $candidate) === 1 && hash_equals($token, $candidate);
    }

    public function remove(): void
    {
        if (is_file($this->path())) {
            @unlink($this->path());
        }
    }

    private function read(): ?string
    {
        $contents = @file_get_contents($this->path());
        $token = is_string($contents) ? trim($contents) : '';

        return preg_match('/^[0-9a-f]{64}$/D', $token) === 1 ? $token : null;
    }

    private function path(): string
    {
        return $this->paths->storage(self::FILE);
    }
}
