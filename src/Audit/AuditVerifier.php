<?php

declare(strict_types=1);

namespace Cms\Audit;

use Cms\Database\Connection;
use Cms\Database\Row;

/**
 * Recomputes the audit hash chain (SECURITY.md §7).
 */
final readonly class AuditVerifier
{
    private const int BATCH = 500;

    public function __construct(private Connection $connection) {}

    /**
     * @return array{valid: bool, entries: int, head: string, broken_at: ?string, reason: ?string}
     */
    public function verify(): array
    {
        $previous = AuditChain::GENESIS;
        $count = 0;
        $lastId = 0;
        do {
            $rows = $this->connection->table(AuditLogger::TABLE)->where('id', '>', $lastId)->orderBy('id')->limit(self::BATCH)->get();
            foreach ($rows as $row) {
                $lastId = Row::int($row, 'id');
                $uuid = bin2hex(Row::string($row, 'uuid'));
                if (!hash_equals($previous, Row::string($row, 'prev_hash'))) {
                    return ['valid' => false, 'entries' => $count, 'head' => bin2hex($previous), 'broken_at' => $uuid, 'reason' => 'prev_hash does not match the preceding entry (an entry was removed or reordered)'];
                }
                $expected = AuditChain::hash($previous, $row);
                if (!hash_equals($expected, Row::string($row, 'hash'))) {
                    return ['valid' => false, 'entries' => $count, 'head' => bin2hex($previous), 'broken_at' => $uuid, 'reason' => 'the entry was modified after it was written'];
                }
                $previous = $expected;
                ++$count;
            }
        } while (count($rows) === self::BATCH);

        return ['valid' => true, 'entries' => $count, 'head' => bin2hex($previous), 'broken_at' => null, 'reason' => null];
    }
}
