<?php

declare(strict_types=1);

namespace Cms\Report;

use Cms\Contracts\Report\ReportQuery;
use Cms\Database\Connection;
use Cms\Database\Row;

/**
 * Counts by local day, week or month without the database's time-zone
 * tables (ADR-036). The database counts rows in 15-minute UTC buckets, and
 * PHP moves each bucket into the site's time zone. Every real UTC offset is a
 * multiple of 15 minutes, so the result is exact, across daylight-saving
 * changes too.
 *
 * @internal
 */
final readonly class TimeBuckets
{
    private const int QUARTER = 900;

    public function __construct(private Connection $db) {}

    /**
     * Rows of $table whose $column falls in the query's period, counted per
     * local bucket, with every bucket of the period present (zero when empty).
     *
     * @param string $where extra SQL conditions (with ? placeholders), or ''
     * @param list<string|int|float|null> $bindings
     *
     * @return array<string, int> label => count, in order
     */
    public function count(ReportQuery $query, string $table, string $column, string $where = '', array $bindings = []): array
    {
        return $this->countEach($query, $table, $column, ['n' => '1 = 1'], $where, $bindings)['n'];
    }

    /**
     * Several counts of the same rows in one scan: each metric is a SQL
     * condition (without placeholders) on a row in the period.
     *
     * @template K of string
     *
     * @param array<K, string> $metrics name => condition
     * @param list<string|int|float|null> $bindings
     *
     * @return array<K, array<string, int>> name => label => count
     */
    public function countEach(ReportQuery $query, string $table, string $column, array $metrics, string $where = '', array $bindings = []): array
    {
        $quoted = '`' . str_replace('`', '', $column) . '`';
        $from = 'FROM ' . $this->db->quoteTable($table) . ' WHERE ' . ($where === '' ? '1 = 1' : '(' . $where . ')');
        $grouped = $this->countBy($query, $from, $quoted, "''", $metrics, $bindings);

        return $grouped[''] ?? array_map(static fn(): array => array_fill_keys(self::labels($query), 0), $metrics);
    }

    /**
     * Counts in one scan per group (such as a content type) and metric.
     *
     * @template K of string
     *
     * @param string $from "FROM … WHERE …" without the period, which is added on $column
     * @param string $column the qualified time column, such as r.`created_at`
     * @param string $group the SQL expression to group by
     * @param array<K, string> $metrics name => condition (without placeholders)
     * @param list<string|int|float|null> $bindings for $from
     *
     * @return array<string, array<K, array<string, int>>> group => name => label => count
     */
    public function countBy(ReportQuery $query, string $from, string $column, string $group, array $metrics, array $bindings = []): array
    {
        $sums = [];
        $aliases = [];
        foreach (array_keys($metrics) as $i => $name) {
            $aliases[$name] = 'm' . $i;
            $sums[] = $metrics[$name] === '1 = 1' ? sprintf('COUNT(*) AS m%d', $i) : sprintf('SUM(CASE WHEN %s THEN 1 ELSE 0 END) AS m%d', $metrics[$name], $i);
        }
        // The connection's time zone is UTC, so UNIX_TIMESTAMP() reads the
        // stored UTC times as they are; a whole number per quarter hour groups
        // faster than a formatted date.
        $sql = sprintf(
            'SELECT %4$s AS g, UNIX_TIMESTAMP(%1$s) DIV %5$d AS k, %3$s %2$s AND %1$s >= ? AND %1$s < ? GROUP BY g, k ORDER BY NULL',
            $column,
            $from,
            implode(', ', $sums),
            $group,
            self::QUARTER,
        );
        $quarters = [];
        foreach ($this->db->select($sql, [...$bindings, self::sql($query->from), self::sql($query->to)]) as $row) {
            $g = Row::string($row, 'g');
            $key = gmdate('Y-m-d H:i', Row::int($row, 'k') * self::QUARTER);
            foreach ($aliases as $name => $alias) {
                $quarters[$g][$name][$key] = Row::int($row, $alias);
            }
        }
        $result = [];
        foreach ($quarters as $g => $byMetric) {
            foreach (array_keys($metrics) as $name) {
                $result[$g][$name] = self::fold($byMetric[$name] ?? [], $query);
            }
        }

        return $result;
    }

    /**
     * Moves UTC quarter-hour counts ("Y-m-d H:i" => n) into local buckets.
     *
     * @param array<string, int> $quarters
     *
     * @return array<string, int>
     */
    public static function fold(array $quarters, ReportQuery $query): array
    {
        $zone = new \DateTimeZone($query->timezone);
        $buckets = array_fill_keys(self::labels($query), 0);
        $utc = new \DateTimeZone('UTC');
        $firstDay = self::firstDayOfWeek($query);
        foreach ($quarters as $quarter => $n) {
            $at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $quarter, $utc);
            if ($at === false) {
                continue;
            }
            $label = self::label($at->setTimezone($zone), $query->group, $firstDay);
            if (isset($buckets[$label])) {
                $buckets[$label] += $n;
            }
        }

        return $buckets;
    }

    /**
     * Every bucket label of the query's period, in order.
     *
     * @return list<string>
     */
    public static function labels(ReportQuery $query): array
    {
        $zone = new \DateTimeZone($query->timezone);
        $firstDay = self::firstDayOfWeek($query);
        $day = $query->from->setTimezone($zone)->setTime(0, 0);
        $end = $query->to->setTimezone($zone);
        $labels = [];
        while ($day < $end) {
            $labels[self::label($day, $query->group, $firstDay)] = true;
            $day = $day->modify('+1 day');
        }

        return array_keys($labels);
    }

    public static function label(\DateTimeImmutable $local, string $group, int $firstDayOfWeek): string
    {
        return match ($group) {
            ReportQuery::MONTH => $local->format('Y-m'),
            ReportQuery::WEEK => $local->modify(sprintf('-%d days', ((int) $local->format('w') - $firstDayOfWeek + 7) % 7))->format('Y-m-d'),
            default => $local->format('Y-m-d'),
        };
    }

    /** 0 for Sunday to 6 for Saturday, from the viewer's locale. */
    public static function firstDayOfWeek(ReportQuery $query): int
    {
        $calendar = \IntlCalendar::createInstance($query->timezone, $query->locale);

        return $calendar === null ? 1 : $calendar->getFirstDayOfWeek() - 1;
    }

    public static function sql(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
