<?php

declare(strict_types=1);

namespace Cms\Report\Reports;

use Cms\Content\Item\ContentStatus;
use Cms\Contracts\Report\ReportColumn;
use Cms\Contracts\Report\ReportFigure;
use Cms\Contracts\Report\ReportFilter;
use Cms\Contracts\Report\ReportInterface;
use Cms\Contracts\Report\ReportQuery;
use Cms\Contracts\Report\ReportResult;
use Cms\Contracts\Report\ReportTable;
use Cms\Contracts\Site\SiteContext;
use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Report\QueryRows;
use Cms\Report\TimeBuckets;
use Psr\Clock\ClockInterface;

/**
 * What the site holds (ADR-036): items by type, status and language,
 * translation coverage, stale and expiring items, items with no owner.
 *
 * @internal
 */
final readonly class ContentOverviewReport implements ReportInterface
{
    public const string KEY = 'content_overview';
    public const int STALE_DAYS = 365;
    public const int EXPIRY_DAYS = 30;
    private const array STATUSES = [ContentStatus::DRAFT, ContentStatus::IN_REVIEW, ContentStatus::SCHEDULED, ContentStatus::PUBLISHED, ContentStatus::ARCHIVED];

    public function __construct(
        private Connection $db,
        private ContentScope $scope,
        private SiteContext $site,
        private ClockInterface $clock,
    ) {}

    public function filters(): array
    {
        return [ReportFilter::TYPE, ReportFilter::LANGUAGE, ReportFilter::DAYS];
    }

    public function description(): string
    {
        return 'reports.content_overview.description';
    }

    public function run(ReportQuery $query): ReportResult
    {
        [$where, $bindings] = $this->scope->where($query);
        $names = $this->scope->names($query->locale);
        $items = $this->db->quoteTable('content_items');
        $types = $this->db->quoteTable('content_types');
        $join = "{$items} i JOIN {$types} t ON t.`id` = i.`content_type_id`";

        $byType = [];
        $byLanguage = [];
        $totals = array_fill_keys(self::STATUSES, 0);
        foreach ($this->db->select("SELECT t.`key` AS type, i.`language_code` AS language, i.`status` AS status, COUNT(*) AS n FROM {$join} WHERE {$where} GROUP BY t.`key`, i.`language_code`, i.`status`", $bindings) as $row) {
            $type = Row::string($row, 'type');
            $language = Row::string($row, 'language');
            $status = Row::string($row, 'status');
            $n = Row::int($row, 'n');
            $byType[$type] ??= ['type' => $names[$type] ?? $type, 'type_key' => $type] + array_fill_keys(self::STATUSES, 0) + ['total' => 0];
            $byLanguage[$language] ??= ['language' => $language] + array_fill_keys(self::STATUSES, 0) + ['total' => 0];
            if (isset($totals[$status])) {
                $byType[$type][$status] += $n;
                $byLanguage[$language][$status] += $n;
                $totals[$status] += $n;
            }
            $byType[$type]['total'] += $n;
            $byLanguage[$language]['total'] += $n;
        }
        ksort($byType);
        ksort($byLanguage);

        $statusColumns = array_map(static fn(string $s): ReportColumn => new ReportColumn($s, 'content.status.' . $s, ReportColumn::NUMBER), self::STATUSES);
        $now = $this->clock->now();
        $days = $query->days > 0 ? $query->days : self::STALE_DAYS;

        return new ReportResult(
            figures: [
                new ReportFigure('reports.figure.items', array_sum($totals)),
                new ReportFigure('content.status.published', $totals[ContentStatus::PUBLISHED]),
                new ReportFigure('content.status.draft', $totals[ContentStatus::DRAFT]),
                new ReportFigure('content.status.in_review', $totals[ContentStatus::IN_REVIEW]),
                new ReportFigure('content.status.scheduled', $totals[ContentStatus::SCHEDULED]),
            ],
            tables: [
                new ReportTable('by_type', 'reports.table.by_type', [
                    new ReportColumn('type', 'reports.column.type'),
                    new ReportColumn('type_key', 'reports.column.type_key', hidden: true),
                    ...$statusColumns,
                    new ReportColumn('total', 'reports.column.total', ReportColumn::NUMBER),
                ], array_values($byType)),
                new ReportTable('by_language', 'reports.table.by_language', [
                    new ReportColumn('language', 'reports.column.language'),
                    ...$statusColumns,
                    new ReportColumn('total', 'reports.column.total', ReportColumn::NUMBER),
                ], array_values($byLanguage)),
                new ReportTable('coverage', 'reports.table.coverage', [
                    new ReportColumn('type', 'reports.column.type'),
                    new ReportColumn('language', 'reports.column.language'),
                    new ReportColumn('groups', 'reports.column.groups', ReportColumn::NUMBER),
                    new ReportColumn('present', 'reports.column.translated', ReportColumn::NUMBER),
                    new ReportColumn('missing', 'reports.column.missing', ReportColumn::NUMBER),
                ], $this->coverage($query, $join, $names), 'reports.coverage.empty'),
                $this->items($query, 'stale', 'reports.table.stale', "i.`status` = 'published' AND i.`updated_at` < ?", [TimeBuckets::sql($now->modify(sprintf('-%d days', $days)))], 'updated_at', 'reports.column.updated'),
                $this->items($query, 'expiring', 'reports.table.expiring', 'i.`unpublish_at` IS NOT NULL AND i.`unpublish_at` >= ? AND i.`unpublish_at` < ?', [TimeBuckets::sql($now), TimeBuckets::sql($now->modify(sprintf('+%d days', self::EXPIRY_DAYS)))], 'unpublish_at', 'reports.column.unpublish_at'),
                $this->items($query, 'no_owner', 'reports.table.no_owner', 'i.`owner_id` IS NULL', [], 'updated_at', 'reports.column.updated'),
            ],
        );
    }

    /**
     * Per type and language: translation groups of the type, how many have
     * the language and how many lack it. Only the site's languages count.
     *
     * @param array<string, string> $names
     *
     * @return list<array<string, string|int>>
     */
    private function coverage(ReportQuery $query, string $join, array $names): array
    {
        if (count($this->site->languages) < 2) {
            return [];
        }
        $base = "i.`deleted_at` IS NULL AND i.`status` <> 'trash'";
        $bindings = [];
        if ($query->type !== null) {
            $base .= ' AND t.`key` = ?';
            $bindings[] = $query->type;
        }
        $groups = [];
        foreach ($this->db->select("SELECT t.`key` AS type, COUNT(DISTINCT i.`translation_group_uuid`) AS n FROM {$join} WHERE {$base} AND t.`key` <> 'reusable_block' GROUP BY t.`key`", $bindings) as $row) {
            $groups[Row::string($row, 'type')] = Row::int($row, 'n');
        }
        $present = [];
        foreach ($this->db->select("SELECT t.`key` AS type, i.`language_code` AS language, COUNT(*) AS n FROM {$join} WHERE {$base} GROUP BY t.`key`, i.`language_code`", $bindings) as $row) {
            $present[Row::string($row, 'type')][Row::string($row, 'language')] = Row::int($row, 'n');
        }
        ksort($groups);
        $languages = $query->language !== null ? [$query->language] : $this->site->languages;
        $rows = [];
        foreach ($groups as $type => $total) {
            foreach ($languages as $language) {
                $have = $present[$type][$language] ?? 0;
                $rows[] = ['type' => $names[$type] ?? $type, 'language' => $language, 'groups' => $total, 'present' => $have, 'missing' => max(0, $total - $have)];
            }
        }

        return $rows;
    }

    /**
     * A list of items; titles and links only for viewers who may see them.
     *
     * @param list<string> $extraBindings
     */
    private function items(ReportQuery $query, string $key, string $title, string $condition, array $extraBindings, string $dateColumn, string $dateLabel): ReportTable
    {
        [$where, $bindings] = $this->scope->where($query);
        $items = $this->db->quoteTable('content_items');
        $types = $this->db->quoteTable('content_types');
        $users = $this->db->quoteTable('users');
        $titles = $query->contentTitles;
        $columns = [
            ...($titles ? [new ReportColumn('title', 'reports.column.title', href: '/admin/content/{type}/{uuid}')] : []),
            new ReportColumn('type', 'reports.column.type_key'),
            new ReportColumn('language', 'reports.column.language'),
            new ReportColumn('status', 'reports.column.status', ReportColumn::LABEL, 'content.status.'),
            new ReportColumn($dateColumn, $dateLabel, ReportColumn::DATETIME),
            new ReportColumn('owner', 'reports.column.owner'),
            new ReportColumn('uuid', 'reports.column.uuid', hidden: true),
        ];
        $rows = new QueryRows(
            $this->db,
            "i.`id` AS _key, i.`uuid`, i.`title`, t.`key` AS type, i.`language_code` AS language, i.`status`, i.`{$dateColumn}` AS at, u.`display_name` AS owner",
            "FROM {$items} i JOIN {$types} t ON t.`id` = i.`content_type_id` LEFT JOIN {$users} u ON u.`id` = i.`owner_id` WHERE {$where} AND {$condition}",
            [...$bindings, ...$extraBindings],
            'i.`id`',
            static fn(array $row): array => [
                ...($titles ? ['title' => Row::string($row, 'title')] : []),
                'type' => Row::string($row, 'type'),
                'language' => Row::string($row, 'language'),
                'status' => Row::string($row, 'status'),
                $dateColumn => substr(Row::nullableString($row, 'at') ?? '', 0, 19),
                'owner' => Row::nullableString($row, 'owner') ?? '',
                'uuid' => IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
            ],
            descending: false,
        );

        return new ReportTable($key, $title, $columns, $rows);
    }
}
