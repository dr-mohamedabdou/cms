<?php

declare(strict_types=1);

namespace Cms\Sdk;

/**
 * The files a scaffolding command will write (ADR-037). Everything is
 * prepared and checked first; write() then creates the new files and updates
 * the changed ones, and if a write fails it removes what it created and
 * restores what it changed, so a refusal leaves nothing behind.
 *
 * @internal
 */
final class Scaffold
{
    /** @var array<string, string> new files: absolute path => contents */
    private array $create = [];
    /** @var array<string, string> existing files to update: absolute path => new contents */
    private array $update = [];

    public function __construct(private readonly string $root) {}

    public function root(): string
    {
        return $this->root;
    }

    /** Adds a new file; refused when it exists already. */
    public function create(string $relative, string $contents): void
    {
        $path = $this->path($relative);
        if (file_exists($path) || isset($this->create[$path])) {
            throw new ScaffoldException(sprintf('%s exists already; nothing was written.', $this->display($path)));
        }
        $this->create[$path] = $contents;
    }

    /** Replaces an existing file's contents (used to add to a manifest, a language file or the entry class). */
    public function update(string $relative, string $contents): void
    {
        $path = $this->path($relative);
        if (!is_file($path) || is_link($path)) {
            throw new ScaffoldException(sprintf('%s is missing; nothing was written.', $this->display($path)));
        }
        $this->update[$path] = $contents;
    }

    /**
     * Writes every file, or none.
     *
     * @return list<string> the paths written, relative to the root
     */
    public function write(): array
    {
        $created = [];
        $directories = [];
        $originals = [];
        try {
            foreach ($this->create as $path => $contents) {
                $directory = dirname($path);
                if (!is_dir($directory)) {
                    $missing = [];
                    for ($d = $directory; !is_dir($d); $d = dirname($d)) {
                        $missing[] = $d;
                    }
                    if (!mkdir($directory, 0o775, true)) {
                        throw new ScaffoldException(sprintf('Cannot create %s.', $this->display($directory)));
                    }
                    array_push($directories, ...$missing);
                }
                if (@file_put_contents($path, $contents, LOCK_EX) === false) {
                    throw new ScaffoldException(sprintf('Cannot write %s.', $this->display($path)));
                }
                $created[] = $path;
            }
            foreach ($this->update as $path => $contents) {
                $originals[$path] = (string) file_get_contents($path);
                if (@file_put_contents($path, $contents, LOCK_EX) === false) {
                    throw new ScaffoldException(sprintf('Cannot write %s.', $this->display($path)));
                }
            }
        } catch (\Throwable $e) {
            foreach ($originals as $path => $contents) {
                @file_put_contents($path, $contents, LOCK_EX);
            }
            foreach (array_reverse($created) as $path) {
                @unlink($path);
            }
            foreach ($directories as $directory) {
                @rmdir($directory);
            }
            throw $e instanceof ScaffoldException ? $e : new ScaffoldException($e->getMessage(), 0, $e);
        }

        $written = array_map($this->relative(...), [...array_keys($this->create), ...array_keys($this->update)]);
        sort($written);

        return $written;
    }

    private function path(string $relative): string
    {
        if (preg_match('#^(?:[A-Za-z0-9_][A-Za-z0-9_.-]*/)*[A-Za-z0-9_][A-Za-z0-9_.-]*$#D', $relative) !== 1 || str_contains($relative, '..')) {
            throw new \LogicException(sprintf('Unsafe path "%s".', $relative));
        }

        return rtrim($this->root, '/') . '/' . $relative;
    }

    private function relative(string $path): string
    {
        return substr($path, strlen(rtrim($this->root, '/')) + 1);
    }

    private function display(string $path): string
    {
        return basename($this->root) . '/' . $this->relative($path);
    }
}
