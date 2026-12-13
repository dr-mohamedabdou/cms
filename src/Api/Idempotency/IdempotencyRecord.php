<?php

declare(strict_types=1);

namespace Cms\Api\Idempotency;

/**
 * The result of IdempotencyStore::begin(): the outcome, the row and, for a
 * replay, the stored response.
 *
 * @internal
 */
final readonly class IdempotencyRecord
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public IdempotencyOutcome $outcome,
        public int $id,
        public int $status = 0,
        public array $headers = [],
        public string $body = '',
    ) {}
}
