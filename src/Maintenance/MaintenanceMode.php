<?php

declare(strict_types=1);

namespace Cms\Maintenance;

use Cms\Foundation\Paths;
use Psr\Clock\ClockInterface;

/**
 * Maintenance mode is a file (storage/maintenance.json), not a database flag, so
 * it works when the database is down or being migrated.
 */
final readonly class MaintenanceMode
{
    public function __construct(private Paths $paths, private ClockInterface $clock) {}

    public function isActive(): bool
    {
        return is_file($this->file());
    }

    /**
     * @param list<string> $allowedIps clients that still see the site (validated IPs)
     */
    public function activate(int $retryAfterSeconds = 300, array $allowedIps = []): void
    {
        foreach ($allowedIps as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                throw new \InvalidArgumentException(sprintf('"%s" is not a valid IP address.', $ip));
            }
        }
        $data = [
            'since' => $this->clock->now()->format(DATE_ATOM),
            'retry_after' => max(0, $retryAfterSeconds),
            'allowed_ips' => array_values($allowedIps),
        ];
        if (file_put_contents($this->file(), json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), LOCK_EX) === false) {
            throw new \RuntimeException('Unable to write storage/maintenance.json.');
        }
    }

    public function deactivate(): void
    {
        if ($this->isActive()) {
            unlink($this->file());
        }
    }

    public function retryAfter(): int
    {
        $retry = $this->data()['retry_after'] ?? 300;

        return is_int($retry) ? $retry : 300;
    }

    public function allows(string $ip): bool
    {
        $allowed = $this->data()['allowed_ips'] ?? [];

        return is_array($allowed) && in_array($ip, $allowed, true);
    }

    /**
     * @return array<mixed>
     */
    private function data(): array
    {
        $raw = @file_get_contents($this->file());
        $data = $raw === false ? null : json_decode($raw, true);

        return is_array($data) ? $data : [];
    }

    private function file(): string
    {
        return $this->paths->storage('maintenance.json');
    }
}
