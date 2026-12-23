<?php

declare(strict_types=1);

namespace Cms\Report\Reports;

use Cms\Audit\AuditLogger;
use Cms\Contracts\Report\ReportColumn;
use Cms\Contracts\Report\ReportFigure;
use Cms\Contracts\Report\ReportFilter;
use Cms\Contracts\Report\ReportInterface;
use Cms\Contracts\Report\ReportQuery;
use Cms\Contracts\Report\ReportResult;
use Cms\Contracts\Report\ReportSeries;
use Cms\Contracts\Report\ReportTable;
use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Report\QueryRows;
use Cms\Report\TimeBuckets;

/**
 * The audit log over a period (ADR-036): counts by action and by day and the
 * matching entries. An export carries every field the hash chain covers,
 * with prev_hash and hash in hex, so the range can be checked offline
 * (SECURITY.md).
 *
 * @internal
 */
final readonly class AuditReport implements ReportInterface
{
    public const string KEY = 'audit';

    public function __construct(private Connection $db, private TimeBuckets $buckets) {}

    public function filters(): array
    {
        return [ReportFilter::PERIOD, ReportFilter::GROUP, ReportFilter::AUDIT];
    }

    public function description(): string
    {
        return 'reports.audit.description';
    }

    public function run(ReportQuery $query): ReportResult
    {
        [$where, $bindings] = $this->where($query);
        $table = $this->db->quoteTable(AuditLogger::TABLE);
        $period = [TimeBuckets::sql($query->from), TimeBuckets::sql($query->to)];
        $daily = $this->buckets->count($query, AuditLogger::TABLE, 'occurred_at', $where, $bindings);
        $byAction = array_map(
            static fn(array $row): array => ['action' => Row::string($row, 'action'), 'entries' => Row::int($row, 'n')],
            $this->db->select("SELECT `action`, COUNT(*) AS n FROM {$table} WHERE `occurred_at` >= ? AND `occurred_at` < ? AND {$where} GROUP BY `action` ORDER BY n DESC, `action` ASC", [...$period, ...$bindings]),
        );
        $entries = new QueryRows(
            $this->db,
            '`id` AS _key, `uuid`, `occurred_at`, `actor_type`, `actor_id`, `actor_label`, `action`, `subject_type`, `subject_id`, `ip`, `user_agent`, `request_id`, `context`, `prev_hash`, `hash`',
            "FROM {$table} WHERE `occurred_at` >= ? AND `occurred_at` < ? AND {$where}",
            [...$period, ...$bindings],
            '`id`',
            static function (array $row): array {
                $ip = Row::nullableString($row, 'ip');
                $subject = Row::nullableString($row, 'subject_type');

                return [
                    'uuid' => IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
                    'occurred_at' => Row::string($row, 'occurred_at'),
                    'actor_type' => Row::string($row, 'actor_type'),
                    'actor_id' => Row::nullableString($row, 'actor_id'),
                    'actor_label' => Row::string($row, 'actor_label'),
                    'action' => Row::string($row, 'action'),
                    'subject' => $subject === null ? '' : $subject . ' ' . (Row::nullableString($row, 'subject_id') ?? ''),
                    'subject_type' => $subject,
                    'subject_id' => Row::nullableString($row, 'subject_id'),
                    'ip' => $ip === null ? null : (inet_ntop($ip) ?: null),
                    'user_agent' => Row::nullableString($row, 'user_agent'),
                    'request_id' => Row::nullableString($row, 'request_id'),
                    'context' => Row::string($row, 'context'),
                    'prev_hash' => bin2hex(Row::string($row, 'prev_hash')),
                    'hash' => bin2hex(Row::string($row, 'hash')),
                ];
            },
        );

        return new ReportResult(
            figures: [new ReportFigure('reports.figure.entries', array_sum($daily)), new ReportFigure('reports.figure.actions', count($byAction))],
            tables: [
                new ReportTable('by_action', 'reports.table.by_action', [
                    new ReportColumn('action', 'audit.field.action'),
                    new ReportColumn('entries', 'reports.figure.entries', ReportColumn::NUMBER),
                ], $byAction),
                new ReportTable('timeline', 'reports.table.timeline', [
                    new ReportColumn('period', 'reports.column.period', ReportColumn::DATE),
                    new ReportColumn('entries', 'reports.figure.entries', ReportColumn::NUMBER),
                ], array_map(static fn(string $label, int $n): array => ['period' => $label, 'entries' => $n], array_keys($daily), array_values($daily))),
                new ReportTable('entries', 'reports.table.entries', [
                    new ReportColumn('occurred_at', 'audit.field.time', ReportColumn::DATETIME),
                    new ReportColumn('action', 'audit.field.action'),
                    new ReportColumn('actor_label', 'audit.field.actor'),
                    new ReportColumn('subject', 'audit.field.subject'),
                    new ReportColumn('ip', 'audit.field.ip'),
                    new ReportColumn('uuid', 'reports.column.uuid', hidden: true),
                    new ReportColumn('actor_type', 'reports.column.actor_type', hidden: true),
                    new ReportColumn('actor_id', 'reports.column.actor_id', hidden: true),
                    new ReportColumn('subject_type', 'reports.column.subject_type', hidden: true),
                    new ReportColumn('subject_id', 'reports.column.subject_id', hidden: true),
                    new ReportColumn('user_agent', 'reports.column.user_agent', hidden: true),
                    new ReportColumn('request_id', 'reports.column.request_id', hidden: true),
                    new ReportColumn('context', 'audit.field.context', hidden: true),
                    new ReportColumn('prev_hash', 'reports.column.prev_hash', hidden: true),
                    new ReportColumn('hash', 'reports.column.hash', hidden: true),
                ], $entries),
            ],
            series: new ReportSeries('reports.series.entries', array_map(static fn(string $label, int $n): array => [$label, $n], array_keys($daily), array_values($daily))),
        );
    }

    /**
     * @return array{0: string, 1: list<string>}
     */
    private function where(ReportQuery $query): array
    {
        $sql = '1 = 1';
        $bindings = [];
        $audit = $query->audit;
        if ($audit['action'] !== '') {
            $sql .= ' AND (`action` = ? OR `action` LIKE ?)';
            $bindings[] = $audit['action'];
            $bindings[] = addcslashes(rtrim($audit['action'], '.'), '%_\\') . '.%';
        }
        if ($audit['actor_type'] !== '') {
            $sql .= ' AND `actor_type` = ?';
            $bindings[] = $audit['actor_type'];
        }
        if ($audit['actor'] !== '') {
            $sql .= ' AND (`actor_id` = ? OR `actor_label` LIKE ?)';
            $bindings[] = $audit['actor'];
            $bindings[] = '%' . addcslashes($audit['actor'], '%_\\') . '%';
        }
        if ($audit['subject_type'] !== '') {
            $sql .= ' AND `subject_type` = ?';
            $bindings[] = $audit['subject_type'];
        }

        return [$sql, $bindings];
    }
}
