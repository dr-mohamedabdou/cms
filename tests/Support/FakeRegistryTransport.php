<?php

declare(strict_types=1);

namespace Cms\Tests\Support;

use Cms\Extension\Marketplace\RegistryTransport;

/**
 * Serves https://registry.test/... from a local folder, so the HTTPS path
 * of the marketplace (ADR-044) runs in tests without a network. Records
 * every URL asked for.
 */
final class FakeRegistryTransport implements RegistryTransport
{
    public const string BASE = 'https://registry.test/';

    public ?string $root = null;

    /** @var list<string> */
    public array $requested = [];

    public bool $offline = false;

    public function download(string $url, string $target, int $maxBytes): void
    {
        $this->requested[] = $url;
        if ($this->offline || $this->root === null || !str_starts_with($url, self::BASE)) {
            throw new \RuntimeException('the registry cannot be reached');
        }
        $file = $this->root . '/' . substr($url, strlen(self::BASE));
        if (str_contains($url, '..') || !is_file($file)) {
            throw new \RuntimeException('HTTP 404');
        }
        if ((int) filesize($file) > $maxBytes) {
            throw new \RuntimeException('the file is too large');
        }
        copy($file, $target);
    }
}
