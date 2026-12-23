<?php

declare(strict_types=1);

namespace Cms\Report\Reports;

use Cms\Contracts\Report\ReportColumn;
use Cms\Contracts\Report\ReportFigure;
use Cms\Contracts\Report\ReportInterface;
use Cms\Contracts\Report\ReportQuery;
use Cms\Contracts\Report\ReportResult;
use Cms\Contracts\Report\ReportTable;
use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Report\QueryRows;

/**
 * The media library's size (ADR-036): files and bytes by kind and disk, the
 * largest files, and files no content uses.
 *
 * @internal
 */
final readonly class MediaReport implements ReportInterface
{
    public const string KEY = 'media';
    public const int LARGEST = 50;

    public function __construct(private Connection $db) {}

    public function filters(): array
    {
        return [];
    }

    public function description(): string
    {
        return 'reports.media.description';
    }

    public function run(ReportQuery $query): ReportResult
    {
        $media = $this->db->quoteTable('media');
        $usage = $this->db->quoteTable('media_usage');
        $byKind = [];
        $byDisk = [];
        $files = 0;
        $bytes = 0;
        foreach ($this->db->select("SELECT `kind`, `disk`, COUNT(*) AS n, COALESCE(SUM(`size`), 0) AS bytes FROM {$media} GROUP BY `kind`, `disk`") as $row) {
            $kind = Row::string($row, 'kind');
            $disk = Row::string($row, 'disk');
            $n = Row::int($row, 'n');
            $size = Row::int($row, 'bytes');
            $byKind[$kind] ??= ['kind' => $kind, 'files' => 0, 'bytes' => 0];
            $byDisk[$disk] ??= ['disk' => $disk, 'files' => 0, 'bytes' => 0];
            $byKind[$kind]['files'] += $n;
            $byKind[$kind]['bytes'] += $size;
            $byDisk[$disk]['files'] += $n;
            $byDisk[$disk]['bytes'] += $size;
            $files += $n;
            $bytes += $size;
        }
        ksort($byKind);
        ksort($byDisk);
        $file = [
            new ReportColumn('name', 'reports.column.file', href: '/admin/media/{uuid}'),
            new ReportColumn('kind', 'reports.column.kind', ReportColumn::LABEL, 'media.kind.'),
            new ReportColumn('disk', 'reports.column.disk', ReportColumn::LABEL, 'media.disk.'),
            new ReportColumn('size', 'reports.column.size', ReportColumn::BYTES),
            new ReportColumn('created_at', 'reports.column.uploaded', ReportColumn::DATETIME),
            new ReportColumn('uuid', 'reports.column.uuid', hidden: true),
        ];
        $map = self::fileRow(...);
        $columns = 'm.`id` AS _key, m.`uuid`, m.`original_name`, m.`kind`, m.`disk`, m.`size`, m.`created_at`';
        $unused = new QueryRows($this->db, $columns, "FROM {$media} m WHERE NOT EXISTS (SELECT 1 FROM {$usage} u WHERE u.`media_id` = m.`id`)", [], 'm.`id`', $map, descending: false);
        $largest = array_map($map, $this->db->select("SELECT {$columns} FROM {$media} m ORDER BY m.`size` DESC, m.`id` ASC LIMIT " . self::LARGEST));
        $bytesColumn = new ReportColumn('bytes', 'reports.column.size', ReportColumn::BYTES);
        $filesColumn = new ReportColumn('files', 'reports.column.files', ReportColumn::NUMBER);

        return new ReportResult(
            figures: [
                new ReportFigure('reports.column.files', $files),
                new ReportFigure('reports.figure.storage', $bytes, ReportColumn::BYTES),
                new ReportFigure('reports.figure.unused', $unused->count()),
            ],
            tables: [
                new ReportTable('by_kind', 'reports.table.by_kind', [new ReportColumn('kind', 'reports.column.kind', ReportColumn::LABEL, 'media.kind.'), $filesColumn, $bytesColumn], array_values($byKind)),
                new ReportTable('by_disk', 'reports.table.by_disk', [new ReportColumn('disk', 'reports.column.disk', ReportColumn::LABEL, 'media.disk.'), $filesColumn, $bytesColumn], array_values($byDisk)),
                new ReportTable('largest', 'reports.table.largest', $file, $largest),
                new ReportTable('unused', 'reports.table.unused', $file, $unused),
            ],
        );
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, string|int>
     */
    private static function fileRow(array $row): array
    {
        return [
            'name' => Row::string($row, 'original_name'),
            'kind' => Row::string($row, 'kind'),
            'disk' => Row::string($row, 'disk'),
            'size' => Row::int($row, 'size'),
            'created_at' => substr(Row::string($row, 'created_at'), 0, 19),
            'uuid' => IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
        ];
    }
}
