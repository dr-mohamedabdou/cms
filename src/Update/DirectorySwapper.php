<?php

declare(strict_types=1);

namespace Cms\Update;

use Cms\Extension\Package\PackageArchive;
use Cms\Foundation\Paths;

/**
 * Puts the replaced directories in place with one rename each, and back
 * again. The previous copies are kept in .cms-update/previous/{from}/ (for
 * the public assets, in a .cms-update folder beside them, so every rename
 * stays on one filesystem).
 *
 * It loads no class while it works, so it is safe to call after the code
 * under it has been replaced.
 *
 * @internal
 */
final readonly class DirectorySwapper
{
    public function __construct(private Paths $paths) {}

    public function workRoot(): string
    {
        return rtrim($this->paths->code(), '/') . '/.cms-update';
    }

    /** The live folder for a manifest directory. */
    public function target(string $directory): string
    {
        return match ($directory) {
            'config/defaults' => rtrim($this->paths->defaultConfig(), '/'),
            'public/assets/core' => rtrim($this->paths->public('assets/core'), '/'),
            'resources' => rtrim($this->paths->resources(), '/'),
            default => rtrim($this->paths->code($directory), '/'),
        };
    }

    /**
     * Replaces each directory by the package's copy.
     *
     * @return list<array{directory: string, target: string, previous: string}>
     *
     * @throws UpdateException on failure, after putting back what was swapped
     */
    public function swap(UpdatePackage $package, string $from): array
    {
        $done = [];
        try {
            foreach ($package->manifest->directories as $directory) {
                $target = $this->target($directory);
                $work = $this->workFor($target);
                $previous = $work . '/previous/' . $from . '/' . str_replace('/', '__', $directory);
                $staged = $this->stage($package->directory($directory), $work, $directory);
                if ($directory === 'bootstrap' && is_file($target . '/paths.php')) {
                    // bootstrap/paths.php is the operator's to edit: keep theirs.
                    @copy($target . '/paths.php', $staged . '/paths.php');
                }
                if (is_file($target . '/.htaccess') && !is_file($staged . '/.htaccess') && !@copy($target . '/.htaccess', $staged . '/.htaccess')) {
                    // Packages carry no dotfiles: the folder keeps its deny rules (SECURITY.md §2).
                    throw new \RuntimeException(sprintf('The access rules of "%s" cannot be kept.', $directory));
                }
                PackageArchive::remove($previous);
                if (!is_dir(dirname($previous)) && !@mkdir(dirname($previous), 0o755, true) && !is_dir(dirname($previous))) {
                    throw new \RuntimeException('The folder for previous versions cannot be created.');
                }
                if (is_dir($target) && !@rename($target, $previous)) {
                    throw new \RuntimeException(sprintf('"%s" cannot be moved aside.', $directory));
                }
                if (!@rename($staged, $target)) {
                    if (is_dir($previous)) {
                        @rename($previous, $target);
                    }
                    throw new \RuntimeException(sprintf('"%s" cannot be put in place.', $directory));
                }
                $done[] = ['directory' => $directory, 'target' => $target, 'previous' => $previous];
                PackageArchive::remove($work . '/staging');
            }
        } catch (\Throwable $e) {
            $this->revert($done);

            throw new UpdateException('updates.error.swap', 'The new files could not be put in place: ' . $e->getMessage(), [], $e);
        }

        return $done;
    }

    /**
     * Puts the previous directories back, newest swap first.
     *
     * @param list<array{directory: string, target: string, previous: string}> $swaps
     *
     * @return list<string> directories that could not be put back
     */
    public function revert(array $swaps): array
    {
        $failed = [];
        foreach (array_reverse($swaps) as $swap) {
            if (!is_dir($swap['previous'])) {
                $failed[] = $swap['directory'];
                continue;
            }
            $aside = $swap['target'] . '.cms-failed-' . bin2hex(random_bytes(4));
            if (is_dir($swap['target']) && !@rename($swap['target'], $aside)) {
                $failed[] = $swap['directory'];
                continue;
            }
            if (!@rename($swap['previous'], $swap['target'])) {
                @rename($aside, $swap['target']);
                $failed[] = $swap['directory'];
                continue;
            }
            PackageArchive::remove($aside);
        }

        return $failed;
    }

    /**
     * Deletes previous copies other than those of $keep.
     */
    public function prunePrevious(?string $keep): void
    {
        $roots = [$this->workRoot()];
        foreach (UpdateManifest::DIRECTORIES as $directory) {
            $roots[] = $this->workFor($this->target($directory));
        }
        foreach (array_unique($roots) as $root) {
            foreach (is_dir($root . '/previous') ? scandir($root . '/previous') ?: [] : [] as $version) {
                if ($version !== '.' && $version !== '..' && $version !== $keep) {
                    PackageArchive::remove($root . '/previous/' . $version);
                }
            }
        }
    }

    private function workFor(string $target): string
    {
        $code = rtrim($this->paths->code(), '/');

        return str_starts_with($target, $code . '/') ? $this->workRoot() : dirname($target) . '/.cms-update';
    }

    /**
     * Moves the package's directory beside its target (same filesystem).
     */
    private function stage(string $source, string $work, string $directory): string
    {
        $staged = $work . '/staging/' . str_replace('/', '__', $directory);
        PackageArchive::remove($staged);
        if (!is_dir(dirname($staged)) && !@mkdir(dirname($staged), 0o755, true) && !is_dir(dirname($staged))) {
            throw new \RuntimeException('The staging folder cannot be created.');
        }
        if (!@rename($source, $staged)) {
            self::copy($source, $staged);
        }

        return $staged;
    }

    private static function copy(string $from, string $to): void
    {
        if (!@mkdir($to, 0o755, true) && !is_dir($to)) {
            throw new \RuntimeException('The staging folder cannot be created.');
        }
        foreach (scandir($from) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            if (is_dir($from . '/' . $name)) {
                self::copy($from . '/' . $name, $to . '/' . $name);
            } elseif (!@copy($from . '/' . $name, $to . '/' . $name)) {
                throw new \RuntimeException('A file cannot be staged.');
            }
        }
    }
}
