<?php

declare(strict_types=1);

namespace Cms\Update;

/**
 * What an update in progress (state.json) or the last finished update
 * (last.json) changed, in {code root}/.cms-update/. It is a file, not a row,
 * because a rollback restores the database.
 *
 * @internal
 */
final readonly class UpdateState
{
    /**
     * @param list<array{directory: string, target: string, previous: string}> $swaps
     * @param list<string> $failingBefore health checks that already failed before the update
     */
    public function __construct(
        public string $uuid,
        public string $from,
        public string $to,
        public string $backup,
        public array $swaps,
        public array $failingBefore,
        public bool $maintenanceWasActive,
        public string $startedAt,
    ) {}

    public function toJson(): string
    {
        return json_encode([
            'uuid' => $this->uuid,
            'from' => $this->from,
            'to' => $this->to,
            'backup' => $this->backup,
            'swaps' => $this->swaps,
            'failing_before' => $this->failingBefore,
            'maintenance_was_active' => $this->maintenanceWasActive,
            'started_at' => $this->startedAt,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    public static function fromFile(string $path): ?self
    {
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (!is_array($data)) {
            return null;
        }
        $strings = [];
        foreach (['uuid', 'from', 'to', 'backup', 'started_at'] as $key) {
            if (!is_string($data[$key] ?? null)) {
                return null;
            }
            $strings[$key] = $data[$key];
        }
        $swaps = [];
        foreach (is_array($data['swaps'] ?? null) ? $data['swaps'] : [] as $swap) {
            if (!is_array($swap) || !is_string($swap['directory'] ?? null) || !is_string($swap['target'] ?? null) || !is_string($swap['previous'] ?? null)) {
                return null;
            }
            $swaps[] = ['directory' => $swap['directory'], 'target' => $swap['target'], 'previous' => $swap['previous']];
        }
        $failing = [];
        foreach (is_array($data['failing_before'] ?? null) ? $data['failing_before'] : [] as $name) {
            if (is_string($name)) {
                $failing[] = $name;
            }
        }

        return new self($strings['uuid'], $strings['from'], $strings['to'], $strings['backup'], $swaps, $failing, ($data['maintenance_was_active'] ?? false) === true, $strings['started_at']);
    }
}
