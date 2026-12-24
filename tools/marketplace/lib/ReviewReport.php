<?php

declare(strict_types=1);

namespace Cms\Tools\Marketplace;

/**
 * The result of `review.php` (ADR-044, docs/MARKETPLACE.md §5): what was
 * reviewed, what the code seems to use and every finding. Saved beside the
 * package as JSON; the registry index records its SHA-256.
 */
final readonly class ReviewReport
{
    public const int FORMAT = 1;

    /**
     * @param array{type: string, slug: string, version: string, archive_sha256: string, checksum: string} $package
     * @param list<string> $declared capabilities the manifest asks for
     * @param list<string> $used capabilities the code seems to use
     * @param ?list<string> $previous capabilities of the previous version, when one was given
     * @param list<string> $hosts network hosts named in the code
     * @param list<array{rule: string, severity: string, file: string, line: int, detail: string, accepted: ?string}> $findings
     */
    public function __construct(
        public string $tool,
        public string $reviewedAt,
        public array $package,
        public array $declared,
        public array $used,
        public ?array $previous,
        public array $hosts,
        public array $findings,
    ) {}

    /**
     * Findings not marked accepted, counting no information-only finding.
     */
    public function unaccepted(): int
    {
        return count(array_filter($this->findings, static fn(array $f): bool => $f['severity'] !== 'info' && $f['accepted'] === null));
    }

    public function accepted(): int
    {
        return count(array_filter($this->findings, static fn(array $f): bool => $f['severity'] !== 'info' && $f['accepted'] !== null));
    }

    public function passed(): bool
    {
        return $this->unaccepted() === 0;
    }

    /**
     * @return array<string, int>
     */
    public function summary(): array
    {
        $summary = ['high' => 0, 'medium' => 0, 'low' => 0, 'info' => 0];
        foreach ($this->findings as $finding) {
            $summary[$finding['severity']] = ($summary[$finding['severity']] ?? 0) + 1;
        }

        return $summary + ['accepted' => $this->accepted(), 'unaccepted' => $this->unaccepted()];
    }

    public function toJson(): string
    {
        return json_encode([
            'format' => self::FORMAT,
            'tool' => $this->tool,
            'reviewed_at' => $this->reviewedAt,
            'package' => $this->package,
            'capabilities' => ['declared' => $this->declared, 'used' => $this->used, 'previous' => $this->previous],
            'network_hosts' => $this->hosts,
            'findings' => $this->findings,
            'summary' => $this->summary(),
            'passed' => $this->passed(),
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /**
     * Reads a saved report; anything not in the shape toJson() writes is refused.
     */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException('The review report is not valid JSON.');
        }
        if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT || !is_array($data['package'] ?? null) || !is_array($data['capabilities'] ?? null) || !is_array($data['findings'] ?? null)) {
            throw new \RuntimeException('The review report is not in the expected format.');
        }
        $package = [];
        foreach (['type', 'slug', 'version', 'archive_sha256', 'checksum'] as $key) {
            $package[$key] = self::string($data['package'][$key] ?? null, 'package.' . $key);
        }
        $capabilities = $data['capabilities'];
        $findings = [];
        foreach ($data['findings'] as $finding) {
            if (!is_array($finding) || !is_int($finding['line'] ?? null)) {
                throw new \RuntimeException('A finding of the review report is malformed.');
            }
            $accepted = $finding['accepted'] ?? null;
            $findings[] = [
                'rule' => self::string($finding['rule'] ?? null, 'rule'),
                'severity' => self::string($finding['severity'] ?? null, 'severity'),
                'file' => self::string($finding['file'] ?? null, 'file'),
                'line' => $finding['line'],
                'detail' => self::string($finding['detail'] ?? null, 'detail'),
                'accepted' => $accepted === null ? null : self::string($accepted, 'accepted'),
            ];
        }

        return new self(
            self::string($data['tool'] ?? null, 'tool'),
            self::string($data['reviewed_at'] ?? null, 'reviewed_at'),
            $package,
            self::strings($capabilities['declared'] ?? null, 'capabilities.declared'),
            self::strings($capabilities['used'] ?? null, 'capabilities.used'),
            ($capabilities['previous'] ?? null) === null ? null : self::strings($capabilities['previous'], 'capabilities.previous'),
            self::strings($data['network_hosts'] ?? null, 'network_hosts'),
            $findings,
        );
    }

    private static function string(mixed $value, string $field): string
    {
        return is_string($value) ? $value : throw new \RuntimeException('The review report has no valid ' . $field . '.');
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value, string $field): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new \RuntimeException('The review report has no valid ' . $field . '.');
        }

        return array_map(static fn(mixed $item): string => self::string($item, $field), $value);
    }
}
