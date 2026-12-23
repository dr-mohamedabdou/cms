<?php

declare(strict_types=1);

namespace Cms\Report\Reports;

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
use Cms\Report\TimeBuckets;

/**
 * What changed in a period (ADR-036): items created, revisions saved, items
 * published and workflow steps, by local day, week or month and by type,
 * and who saved the most revisions. Items trashed since still count.
 *
 * @internal
 */
final readonly class ContentActivityReport implements ReportInterface
{
    public const string KEY = 'content_activity';
    public const int CONTRIBUTORS = 20;
    private const array METRICS = ['created', 'revisions', 'published', 'submitted', 'approved', 'rejected'];

    public function __construct(
        private Connection $db,
        private TimeBuckets $buckets,
        private ContentScope $scope,
    ) {}

    public function filters(): array
    {
        return [ReportFilter::PERIOD, ReportFilter::GROUP, ReportFilter::TYPE, ReportFilter::LANGUAGE];
    }

    public function description(): string
    {
        return 'reports.content_activity.description';
    }

    public function run(ReportQuery $query): ReportResult
    {
        [$items, $bindings] = $this->itemCondition($query);
        $i = $this->db->quoteTable('content_items');
        $labels = TimeBuckets::labels($query);
        // One scan per table, by quarter hour and type; the timeline and the
        // by-type table are both sums of it.
        $created = $this->buckets->countBy($query, "FROM {$i} i WHERE {$items}", 'i.`created_at`', 'i.`content_type_id`', ['created' => '1 = 1'], $bindings);
        $revisions = $this->buckets->countBy($query, 'FROM ' . $this->db->quoteTable('content_revisions') . " r JOIN {$i} i ON i.`id` = r.`content_item_id` WHERE {$items}", 'r.`created_at`', 'i.`content_type_id`', ['revisions' => '1 = 1'], $bindings);
        $events = $this->buckets->countBy($query, 'FROM ' . $this->db->quoteTable('workflow_events') . " e JOIN {$i} i ON i.`id` = e.`content_item_id` WHERE {$items}", 'e.`created_at`', 'i.`content_type_id`', [
            'published' => "e.`to_state` = 'published' AND e.`from_state` <> 'published'",
            'submitted' => "e.`transition` = 'submit'",
            'approved' => "e.`transition` = 'approve'",
            'rejected' => "e.`transition` = 'reject'",
        ], $bindings);

        $series = array_fill_keys(self::METRICS, array_fill_keys($labels, 0));
        $perType = [];
        foreach ([$created, $revisions, $events] as $grouped) {
            foreach ($grouped as $typeId => $metrics) {
                foreach ($metrics as $metric => $counts) {
                    foreach ($counts as $label => $n) {
                        $series[$metric][$label] = ($series[$metric][$label] ?? 0) + $n;
                    }
                    $perType[$typeId][$metric] = ($perType[$typeId][$metric] ?? 0) + array_sum($counts);
                }
            }
        }
        $timeline = [];
        foreach ($labels as $label) {
            $row = ['period' => $label];
            foreach (self::METRICS as $metric) {
                $row[$metric] = $series[$metric][$label] ?? 0;
            }
            $timeline[] = $row;
        }
        $metricColumns = [
            new ReportColumn('created', 'reports.column.created', ReportColumn::NUMBER),
            new ReportColumn('revisions', 'reports.column.revisions', ReportColumn::NUMBER),
            new ReportColumn('published', 'reports.column.published', ReportColumn::NUMBER),
        ];

        return new ReportResult(
            figures: [
                new ReportFigure('reports.column.created', array_sum($series['created'])),
                new ReportFigure('reports.column.revisions', array_sum($series['revisions'])),
                new ReportFigure('reports.column.published', array_sum($series['published'])),
                new ReportFigure('reports.column.approved', array_sum($series['approved'])),
            ],
            tables: [
                new ReportTable('timeline', 'reports.table.timeline', [
                    new ReportColumn('period', 'reports.column.period', ReportColumn::DATE),
                    ...$metricColumns,
                    new ReportColumn('submitted', 'reports.column.submitted', ReportColumn::NUMBER),
                    new ReportColumn('approved', 'reports.column.approved', ReportColumn::NUMBER),
                    new ReportColumn('rejected', 'reports.column.rejected', ReportColumn::NUMBER),
                ], $timeline),
                new ReportTable('by_type', 'reports.table.by_type', [
                    new ReportColumn('type', 'reports.column.type'),
                    new ReportColumn('type_key', 'reports.column.type_key', hidden: true),
                    ...$metricColumns,
                ], $this->byType($perType, $query->locale)),
                new ReportTable('contributors', 'reports.table.contributors', [
                    new ReportColumn('name', 'reports.column.person'),
                    new ReportColumn('revisions', 'reports.column.revisions', ReportColumn::NUMBER),
                    new ReportColumn('items', 'reports.column.items', ReportColumn::NUMBER),
                    new ReportColumn('uuid', 'reports.column.uuid', hidden: true),
                ], $this->contributors($query, $items, $bindings)),
            ],
            series: new ReportSeries('reports.series.revisions', array_map(static fn(string $label, int $n): array => [$label, $n], array_keys($series['revisions']), array_values($series['revisions']))),
        );
    }

    /**
     * The type and language filters as a condition on content_items "i".
     *
     * @return array{0: string, 1: list<string>}
     */
    private function itemCondition(ReportQuery $query): array
    {
        $sql = '1 = 1';
        $bindings = [];
        if ($query->type !== null) {
            $sql .= ' AND i.`content_type_id` = (SELECT `id` FROM ' . $this->db->quoteTable('content_types') . ' WHERE `key` = ?)';
            $bindings[] = $query->type;
        }
        if ($query->language !== null) {
            $sql .= ' AND i.`language_code` = ?';
            $bindings[] = $query->language;
        }

        return [$sql, $bindings];
    }

    /**
     * @param array<string, array<string, int>> $perType type id => metric => count
     *
     * @return list<array{type: string, type_key: string, created: int, revisions: int, published: int}>
     */
    private function byType(array $perType, string $locale): array
    {
        $names = $this->scope->names($locale);
        $keys = [];
        foreach ($this->db->select('SELECT `id`, `key` FROM ' . $this->db->quoteTable('content_types')) as $row) {
            $keys[(string) Row::int($row, 'id')] = Row::string($row, 'key');
        }
        $rows = [];
        foreach ($perType as $typeId => $counts) {
            $key = $keys[(string) $typeId] ?? (string) $typeId;
            $rows[$key] = ['type' => $names[$key] ?? $key, 'type_key' => $key, 'created' => $counts['created'] ?? 0, 'revisions' => $counts['revisions'] ?? 0, 'published' => $counts['published'] ?? 0];
        }
        ksort($rows);

        return array_values(array_filter($rows, static fn(array $row): bool => $row['created'] + $row['revisions'] + $row['published'] > 0));
    }

    /**
     * The people who saved the most revisions; without a filter, revisions
     * are counted without looking up their items.
     *
     * @param list<string> $bindings
     *
     * @return list<array<string, string|int>>
     */
    private function contributors(ReportQuery $query, string $items, array $bindings): array
    {
        $revisions = $this->db->quoteTable('content_revisions');
        $join = $bindings === [] ? '' : ' JOIN ' . $this->db->quoteTable('content_items') . ' i ON i.`id` = r.`content_item_id`';
        $top = $this->db->select(
            "SELECT r.`author_id`, COUNT(*) AS revisions, COUNT(DISTINCT r.`content_item_id`) AS touched FROM {$revisions} r{$join} WHERE {$items} AND r.`author_id` IS NOT NULL AND r.`created_at` >= ? AND r.`created_at` < ? GROUP BY r.`author_id` ORDER BY revisions DESC, r.`author_id` ASC LIMIT " . self::CONTRIBUTORS,
            [...$bindings, TimeBuckets::sql($query->from), TimeBuckets::sql($query->to)],
        );
        if ($top === []) {
            return [];
        }
        $ids = array_map(static fn(array $row): int => Row::int($row, 'author_id'), $top);
        $people = [];
        foreach ($this->db->select('SELECT `id`, `uuid`, `display_name` FROM ' . $this->db->quoteTable('users') . ' WHERE `id` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')', $ids) as $row) {
            $people[Row::int($row, 'id')] = $row;
        }
        $rows = [];
        foreach ($top as $row) {
            $person = $people[Row::int($row, 'author_id')] ?? null;
            if ($person !== null) {
                $rows[] = ['name' => Row::string($person, 'display_name'), 'revisions' => Row::int($row, 'revisions'), 'items' => Row::int($row, 'touched'), 'uuid' => IdGenerator::bytesToUuid(Row::string($person, 'uuid'))];
            }
        }

        return $rows;
    }
}
