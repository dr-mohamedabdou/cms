<?php

declare(strict_types=1);

namespace Cms\Foundation;

/**
 * Filesystem locations of an installation.
 *
 * The *code root* holds the core (src/, vendor/, resources/, database/, config/defaults/).
 * The *site root* holds everything that belongs to one website (config/, storage/, extensions/).
 * They are the same directory by default; separating them lets several independent
 * installations share one read-only copy of the core (ADR-017).
 * The *public path* is the web document root (public/ by default, or public_html on
 * cPanel split layouts).
 */
final readonly class Paths
{
    public string $codeRoot;
    public string $siteRoot;
    public string $publicPath;

    public function __construct(string $codeRoot, string $siteRoot, string $publicPath)
    {
        $this->codeRoot = self::normalize($codeRoot);
        $this->siteRoot = self::normalize($siteRoot);
        $this->publicPath = self::normalize($publicPath);
    }

    public static function detect(string $codeRoot, ?string $publicPath = null, ?string $siteRoot = null): self
    {
        $siteRoot = $siteRoot !== null && $siteRoot !== '' ? $siteRoot : $codeRoot;
        $publicPath = $publicPath !== null && $publicPath !== '' ? $publicPath : rtrim($siteRoot, '/\\') . '/public';

        return new self($codeRoot, $siteRoot, $publicPath);
    }

    public function code(string $path = ''): string
    {
        return self::join($this->codeRoot, $path);
    }

    /** Shipped configuration defaults (part of the code). */
    public function defaultConfig(string $path = ''): string
    {
        return self::join($this->codeRoot . '/config/defaults', $path);
    }

    /** Site configuration (generated, secret, never web-accessible). */
    public function config(string $path = ''): string
    {
        return self::join($this->siteRoot . '/config', $path);
    }

    public function storage(string $path = ''): string
    {
        return self::join($this->siteRoot . '/storage', $path);
    }

    public function cache(string $path = ''): string
    {
        return self::join($this->siteRoot . '/storage/cache', $path);
    }

    public function logs(string $path = ''): string
    {
        return self::join($this->siteRoot . '/storage/logs', $path);
    }

    public function extensions(string $path = ''): string
    {
        return self::join($this->siteRoot . '/extensions', $path);
    }

    public function public(string $path = ''): string
    {
        return self::join($this->publicPath, $path);
    }

    public function media(string $path = ''): string
    {
        return self::join($this->publicPath . '/media', $path);
    }

    public function migrations(string $path = ''): string
    {
        return self::join($this->codeRoot . '/database/migrations', $path);
    }

    public function resources(string $path = ''): string
    {
        return self::join($this->codeRoot . '/resources', $path);
    }

    private static function normalize(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $real = realpath($path);
        if ($real !== false) {
            $path = str_replace('\\', '/', $real);
        }

        return $path === '/' ? $path : rtrim($path, '/');
    }

    private static function join(string $base, string $path): string
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');
        if (str_contains('/' . $path . '/', '/../')) {
            throw new \InvalidArgumentException('Relative path segments ("..") are not allowed: ' . $path);
        }

        return $path === '' ? $base : $base . '/' . $path;
    }
}
