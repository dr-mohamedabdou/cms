<?php

declare(strict_types=1);

namespace Cms\Frontend;

use Cms\Foundation\Config\Config;
use Cms\Foundation\Paths;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * File-based full-page cache for anonymous visitors (ADR-027). Each entry
 * keeps the nonce the page was rendered with, so every hit can be served
 * with a fresh one. Works on shared hosting: no shared memory, no daemon.
 */
final readonly class PageCache
{
    public const int MAX_BYTES = 2_097_152;

    public function __construct(
        private Paths $paths,
        private Config $config,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    public function enabled(): bool
    {
        return $this->config->bool('cache.page.enabled', true) && $this->ttl() > 0;
    }

    public function ttl(): int
    {
        return $this->config->int('cache.page.ttl', 3600);
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string, nonce: string}|null
     */
    public function get(string $key): ?array
    {
        $file = $this->file($key);
        $raw = is_file($file) ? @file_get_contents($file) : false;
        if (!is_string($raw)) {
            return null;
        }
        $entry = json_decode($raw, true);
        if (!is_array($entry) || !is_int($entry['created'] ?? null) || !is_string($entry['body'] ?? null) || !is_string($entry['nonce'] ?? null)
            || !is_int($entry['status'] ?? null) || !is_array($entry['headers'] ?? null)) {
            return null;
        }
        if ($entry['created'] + $this->ttl() <= $this->clock->now()->getTimestamp()) {
            @unlink($file);

            return null;
        }
        $headers = [];
        foreach ($entry['headers'] as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $headers[$name] = $value;
            }
        }

        return ['status' => $entry['status'], 'headers' => $headers, 'body' => $entry['body'], 'nonce' => $entry['nonce']];
    }

    /**
     * @param array<string, string> $headers
     */
    public function put(string $key, int $status, array $headers, string $body, string $nonce): void
    {
        if (strlen($body) > self::MAX_BYTES) {
            return;
        }
        $directory = $this->directory();
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            $this->logger->warning('The page cache directory could not be created.', ['directory' => $directory]);

            return;
        }
        $json = json_encode(['created' => $this->clock->now()->getTimestamp(), 'status' => $status, 'headers' => $headers, 'nonce' => $nonce, 'body' => $body], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return;
        }
        $temporary = $directory . '/.' . bin2hex(random_bytes(8)) . '.tmp';
        if (@file_put_contents($temporary, $json, LOCK_EX) === false || !@rename($temporary, $this->file($key))) {
            @unlink($temporary);
        }
    }

    /** Removes every cached page. */
    public function flush(): void
    {
        foreach (glob($this->directory() . '/*.json') ?: [] as $file) {
            @unlink($file);
        }
    }

    /** Event listener: content, menus, themes or settings changed. */
    public function onChange(object $event): void
    {
        $this->flush();
    }

    public function count(): int
    {
        return count(glob($this->directory() . '/*.json') ?: []);
    }

    private function directory(): string
    {
        return $this->paths->cache('pages');
    }

    private function file(string $key): string
    {
        return $this->directory() . '/' . hash('sha256', $key) . '.json';
    }
}
