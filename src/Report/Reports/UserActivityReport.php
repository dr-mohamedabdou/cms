<?php

declare(strict_types=1);

namespace Cms\Report\Reports;

use Cms\Audit\AuditLogger;
use Cms\Auth\Rbac\RoleRepository;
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
use Psr\Clock\ClockInterface;

/**
 * Who signs in (ADR-036): sign-ins, failures and lockouts from the audit
 * log, accounts by role and status, and the accounts that need attention.
 * People are named by display name and UUID, never by e-mail address.
 *
 * @internal
 */
final readonly class UserActivityReport implements ReportInterface
{
    public const string KEY = 'user_activity';
    public const int INACTIVE_DAYS = 90;

    public function __construct(
        private Connection $db,
        private TimeBuckets $buckets,
        private RoleRepository $roles,
        private ClockInterface $clock,
    ) {}

    public function filters(): array
    {
        return [ReportFilter::PERIOD, ReportFilter::GROUP, ReportFilter::DAYS];
    }

    public function description(): string
    {
        return 'reports.user_activity.description';
    }

    public function run(ReportQuery $query): ReportResult
    {
        $signins = $this->buckets->count($query, AuditLogger::TABLE, 'occurred_at', '`action` = ?', ['auth.login.succeeded']);
        $failed = $this->buckets->count($query, AuditLogger::TABLE, 'occurred_at', '`action` = ?', ['auth.login.failed']);
        $locked = $this->buckets->count($query, AuditLogger::TABLE, 'occurred_at', '`action` = ?', ['auth.account.locked']);
        $timeline = [];
        foreach ($signins as $label => $n) {
            $timeline[] = ['period' => $label, 'succeeded' => $n, 'failed' => $failed[$label] ?? 0, 'locked' => $locked[$label] ?? 0];
        }
        $users = $this->db->quoteTable('users');
        $status = ['active' => 0, 'invited' => 0, 'suspended' => 0];
        foreach ($this->db->select("SELECT `status`, COUNT(*) AS n FROM {$users} WHERE `deleted_at` IS NULL GROUP BY `status`") as $row) {
            $status[Row::string($row, 'status')] = Row::int($row, 'n');
        }
        $now = $this->clock->now();
        $days = $query->days > 0 ? $query->days : self::INACTIVE_DAYS;
        $person = [
            new ReportColumn('name', 'reports.column.person', href: '/admin/users/{uuid}'),
            new ReportColumn('last_login_at', 'reports.column.last_login', ReportColumn::DATETIME),
        ];
        $uuid = new ReportColumn('uuid', 'reports.column.uuid', hidden: true);

        return new ReportResult(
            figures: [
                new ReportFigure('reports.figure.active_accounts', $status['active']),
                new ReportFigure('reports.column.signins', array_sum($signins)),
                new ReportFigure('reports.column.failed', array_sum($failed)),
                new ReportFigure('reports.column.locked', array_sum($locked)),
            ],
            tables: [
                new ReportTable('timeline', 'reports.table.signins', [
                    new ReportColumn('period', 'reports.column.period', ReportColumn::DATE),
                    new ReportColumn('succeeded', 'reports.column.signins', ReportColumn::NUMBER),
                    new ReportColumn('failed', 'reports.column.failed', ReportColumn::NUMBER),
                    new ReportColumn('locked', 'reports.column.locked', ReportColumn::NUMBER),
                ], $timeline),
                new ReportTable('by_role', 'reports.table.by_role', [
                    new ReportColumn('role', 'reports.column.role'),
                    new ReportColumn('active', 'users.status.active', ReportColumn::NUMBER),
                    new ReportColumn('invited', 'users.status.invited', ReportColumn::NUMBER),
                    new ReportColumn('suspended', 'users.status.suspended', ReportColumn::NUMBER),
                ], $this->byRole($query->locale)),
                $this->people('inactive', 'reports.table.inactive', '(u.`last_login_at` IS NULL OR u.`last_login_at` < ?)', [TimeBuckets::sql($now->modify(sprintf('-%d days', $days)))], [...$person, new ReportColumn('created_at', 'reports.column.created_at', ReportColumn::DATETIME), $uuid]),
                $this->people('no_two_factor', 'reports.table.no_two_factor', 'u.`two_factor_enabled_at` IS NULL', [], [...$person, $uuid]),
                $this->people('locked_now', 'reports.table.locked_now', 'u.`locked_until` IS NOT NULL AND u.`locked_until` > ?', [TimeBuckets::sql($now)], [...$person, new ReportColumn('locked_until', 'reports.column.locked_until', ReportColumn::DATETIME), $uuid]),
            ],
            series: new ReportSeries('reports.series.signins', array_map(static fn(string $label, int $n): array => [$label, $n], array_keys($signins), array_values($signins))),
        );
    }

    /**
     * @return list<array<string, string|int>>
     */
    private function byRole(string $locale): array
    {
        $counts = [];
        $sql = 'SELECT r.`slug`, u.`status`, COUNT(*) AS n FROM ' . $this->db->quoteTable('user_roles') . ' ur JOIN ' . $this->db->quoteTable('roles') . ' r ON r.`id` = ur.`role_id` JOIN '
            . $this->db->quoteTable('users') . ' u ON u.`id` = ur.`user_id` WHERE u.`deleted_at` IS NULL GROUP BY r.`slug`, u.`status`';
        foreach ($this->db->select($sql) as $row) {
            $counts[Row::string($row, 'slug')][Row::string($row, 'status')] = Row::int($row, 'n');
        }
        $rows = [];
        foreach ($this->roles->all() as $role) {
            $rows[] = ['role' => $role->label($locale), 'active' => $counts[$role->slug]['active'] ?? 0, 'invited' => $counts[$role->slug]['invited'] ?? 0, 'suspended' => $counts[$role->slug]['suspended'] ?? 0];
        }

        return $rows;
    }

    /**
     * Active accounts matching a condition, oldest account first.
     *
     * @param list<string> $bindings
     * @param list<ReportColumn> $columns
     */
    private function people(string $key, string $title, string $condition, array $bindings, array $columns): ReportTable
    {
        $rows = new QueryRows(
            $this->db,
            'u.`id` AS _key, u.`uuid`, u.`display_name`, u.`last_login_at`, u.`created_at`, u.`locked_until`',
            'FROM ' . $this->db->quoteTable('users') . " u WHERE u.`deleted_at` IS NULL AND u.`status` = 'active' AND {$condition}",
            $bindings,
            'u.`id`',
            static fn(array $row): array => [
                'name' => Row::string($row, 'display_name'),
                'last_login_at' => substr(Row::nullableString($row, 'last_login_at') ?? '', 0, 19),
                'created_at' => substr(Row::nullableString($row, 'created_at') ?? '', 0, 19),
                'locked_until' => substr(Row::nullableString($row, 'locked_until') ?? '', 0, 19),
                'uuid' => IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
            ],
            descending: false,
        );

        return new ReportTable($key, $title, $columns, $rows);
    }
}
