<?php

declare(strict_types=1);

namespace Cms\Backup\Files;

/**
 * Extracts the files of a backup into a staging folder beside each target,
 * then swaps the folders in one rename each. Until swap() the live folders
 * are untouched; rollback() puts back the previous folders after a swap.
 * A "merge" area (the configuration folder, which also holds the shipped
 * defaults) has only its restored top-level files replaced, one by one.
 *
 * @internal
 */
final class FileRestorer
{
    /** @var array<string, string> area => target folder */
    private array $targets;
    /** @var array<string, string> area => staging folder */
    private array $staging = [];
    /** @var array<string, string> area => previous folder (after swap) */
    private array $previous = [];
    /** @var list<string> */
    private array $merge;
    /** @var array<string, ?string> replaced file => its previous copy (null: there was none) */
    private array $replaced = [];
    /** @var resource|null */
    private $handle = null;
    private int $expected = 0;
    private int $written = 0;
    private string $token;

    /**
     * @param array<string, string> $targets area => folder to replace
     * @param list<string> $merge areas whose top-level files are replaced one by one
     */
    public function __construct(array $targets, array $merge = [])
    {
        $this->targets = $targets;
        $this->merge = $merge;
        $this->token = bin2hex(random_bytes(6));
    }

    /**
     * @param array<mixed> $header the FILE record
     */
    public function open(array $header): void
    {
        $area = is_string($header['area'] ?? null) ? $header['area'] : '';
        $path = is_string($header['path'] ?? null) ? $header['path'] : '';
        $size = $header['size'] ?? null;
        $mode = $header['mode'] ?? 0o644;
        $merged = in_array($area, $this->merge, true);
        if (!isset($this->targets[$area]) || !FileArchiver::validPath($path) || ($merged && str_contains($path, '/')) || !is_int($size) || $size < 0 || $this->handle !== null) {
            throw new \UnexpectedValueException('The backup contains an invalid file entry.');
        }
        $file = $this->stagingFor($area) . '/' . $path;
        $directory = dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new \RuntimeException('A folder cannot be created while restoring files.');
        }
        $handle = @fopen($file, 'xb');
        if ($handle === false) {
            throw new \RuntimeException('A file cannot be created while restoring files.');
        }
        $this->handle = $handle;
        $this->expected = $size;
        $this->written = 0;
        @chmod($file, is_int($mode) ? ($mode & 0o666) | 0o600 : 0o644);
    }

    public function write(string $data): void
    {
        if ($this->handle === null || $this->written + strlen($data) > $this->expected) {
            throw new \UnexpectedValueException('The backup contains file data outside a file.');
        }
        if (fwrite($this->handle, $data) !== strlen($data)) {
            throw new \RuntimeException('A file cannot be written while restoring (is the disk full?).');
        }
        $this->written += strlen($data);
    }

    public function close(): void
    {
        if ($this->handle === null || $this->written !== $this->expected) {
            throw new \UnexpectedValueException('A file in the backup has the wrong size.');
        }
        fclose($this->handle);
        $this->handle = null;
    }

    /** Replaces each target folder by its staged copy (an empty folder when the backup had none). */
    public function swap(): void
    {
        if ($this->handle !== null) {
            throw new \UnexpectedValueException('The backup ends inside a file.');
        }
        foreach ($this->targets as $area => $target) {
            if (in_array($area, $this->merge, true)) {
                $this->swapFiles($area, $target);

                continue;
            }
            $staged = $this->stagingFor($area);
            $old = $target . '.old-' . $this->token;
            if (is_dir($target) && !@rename($target, $old)) {
                throw new \RuntimeException(sprintf('The folder "%s" cannot be replaced.', basename($target)));
            }
            if (!@rename($staged, $target)) {
                if (is_dir($old)) {
                    @rename($old, $target);
                }
                throw new \RuntimeException(sprintf('The folder "%s" cannot be replaced.', basename($target)));
            }
            unset($this->staging[$area]);
            if (is_dir($old)) {
                $this->previous[$area] = $old;
            }
        }
    }

    private function swapFiles(string $area, string $target): void
    {
        if (!isset($this->staging[$area])) {
            return;
        }
        $staged = $this->staging[$area];
        foreach (scandir($staged) ?: [] as $name) {
            if ($name === '.' || $name === '..' || !is_file($staged . '/' . $name)) {
                continue;
            }
            $file = $target . '/' . $name;
            $old = null;
            if (is_file($file)) {
                $old = $file . '.old-' . $this->token;
                if (!@rename($file, $old)) {
                    throw new \RuntimeException(sprintf('The file "%s" cannot be replaced.', $name));
                }
            }
            $this->replaced[$file] = $old;
            if (!@rename($staged . '/' . $name, $file)) {
                throw new \RuntimeException(sprintf('The file "%s" cannot be replaced.', $name));
            }
        }
    }

    /** Puts the previous folders back (after a failure later in the restore). */
    public function rollback(): void
    {
        foreach ($this->replaced as $file => $old) {
            @unlink($file);
            if ($old !== null) {
                @rename($old, $file);
            }
        }
        $this->replaced = [];
        foreach ($this->previous as $area => $old) {
            $target = $this->targets[$area];
            self::remove($target);
            @rename($old, $target);
        }
        $this->previous = [];
        $this->cleanup();
    }

    /** Removes staging and previous folders. */
    public function cleanup(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
            $this->handle = null;
        }
        foreach ($this->staging as $staged) {
            self::remove($staged);
        }
        foreach ($this->previous as $old) {
            self::remove($old);
        }
        foreach ($this->replaced as $old) {
            if ($old !== null) {
                @unlink($old);
            }
        }
        $this->replaced = [];
        $this->staging = [];
        $this->previous = [];
    }

    private function stagingFor(string $area): string
    {
        if (!isset($this->staging[$area])) {
            $folder = $this->targets[$area] . '.restore-' . $this->token;
            if (!is_dir($folder) && !@mkdir($folder, 0o775, true) && !is_dir($folder)) {
                throw new \RuntimeException('The staging folder cannot be created.');
            }
            $this->staging[$area] = $folder;
        }

        return $this->staging[$area];
    }

    public static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::remove($path . '/' . $name);
            }
        }
        @rmdir($path);
    }
}
