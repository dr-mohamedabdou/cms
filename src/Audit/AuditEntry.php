<?php

declare(strict_types=1);

namespace Cms\Audit;

use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;

/**
 * One audit-log row, for display.
 */
final readonly class AuditEntry
{
    /**
     * @param array<mixed> $context
     */
    public function __construct(
        public string $uuid,
        public \DateTimeImmutable $occurredAt,
        public string $actorType,
        public string $actorLabel,
        public string $action,
        public ?string $subjectType,
        public ?string $subjectId,
        public ?string $ip,
        public array $context,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $ip = Row::nullableString($row, 'ip');
        $context = json_decode(Row::string($row, 'context'), true);

        return new self(
            IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
            new \DateTimeImmutable(Row::string($row, 'occurred_at'), new \DateTimeZone('UTC')),
            Row::string($row, 'actor_type'),
            Row::string($row, 'actor_label'),
            Row::string($row, 'action'),
            Row::nullableString($row, 'subject_type'),
            Row::nullableString($row, 'subject_id'),
            $ip === null ? null : (inet_ntop($ip) ?: null),
            is_array($context) ? $context : [],
        );
    }

    /**
     * The context as indented JSON, for display (escaped by the template).
     */
    public function contextJson(): string
    {
        return $this->context === [] ? '' : (string) json_encode($this->context, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
